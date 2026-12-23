<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * Renaming option names on every variant of a product, all of them or none
 * (`POST /api/vendor/products/{id}/option-renames`, US-CAT-01).
 */

/**
 * A product with 3 option names, two active variants and an archived one.
 */
function productWithThreeOptionNames(Store $store): Product
{
    $product = Product::factory()->active()->for($store)->create();
    variantWithOptions($product, ['Color' => 'Red', 'Size' => 'S', 'Material' => 'Cotton'], 'color:red|material:cotton|size:s');
    variantWithOptions($product, ['Color' => 'Blue', 'Size' => 'M', 'Material' => 'Wool'], 'color:blue|material:wool|size:m');
    variantWithOptions($product, ['Color' => 'Red', 'Size' => 'M', 'Material' => 'Cotton'], 'color:red|material:cotton|size:m', isArchived: true);

    return $product;
}

/**
 * @param  array<string, string>  $options
 */
function variantWithOptions(Product $product, array $options, string $signature, bool $isArchived = false): ProductVariant
{
    $factory = ProductVariant::factory()->for($product);

    return ($isArchived ? $factory->archived() : $factory)->create(['attributes' => $options, 'options_signature' => $signature]);
}

/**
 * A product whose one variant has three values of 50 characters, so its signature is mostly values.
 */
function productWithLongValues(Store $store): Product
{
    $product = Product::factory()->active()->for($store)->create();
    [$color, $size, $material] = [str_repeat('a', 50), str_repeat('b', 50), str_repeat('c', 50)];
    variantWithOptions($product, ['Color' => $color, 'Size' => $size, 'Material' => $material], "color:{$color}|material:{$material}|size:{$size}");

    return $product;
}

/**
 * The options and signature of each of the product's variants, in the order they were made.
 *
 * @return list<array{array<string, string>, string}>
 */
function variantOptionsOf(Product $product): array
{
    return ProductVariant::query()->where('product_id', $product->id)->orderBy('id')->get()
        ->map(fn (ProductVariant $variant): array => [$variant->attributes, $variant->options_signature])
        ->all();
}

function optionRenameUrl(int $productId): string
{
    return "/api/vendor/products/{$productId}/option-renames";
}

/**
 * A variant with one option, committed by a second database session. Row locks only conflict between
 * sessions, and a second session can't see the rows of the test's own transaction.
 */
function committedVariant(): ProductVariant
{
    config(['database.connections.other' => config('database.connections.pgsql')]);
    DB::connection('other')->statement("SET lock_timeout = '5s'");

    return DB::usingConnection('other', fn (): ProductVariant => ProductVariant::factory()
        ->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red']));
}

function vendorOf(ProductVariant $variant): User
{
    return User::query()->findOrFail(Store::query()->findOrFail($variant->store_id)->owner_id);
}

/**
 * Opens a transaction in the second session that holds the lock an order line's foreign key takes on
 * its variant. A rename that waited for it, instead of giving up, is cut off after 5 seconds.
 */
function lockAsAnOrderLineDoes(ProductVariant $variant): Connection
{
    $session = DB::connection('other');
    $session->beginTransaction();
    $session->select('SELECT 1 FROM product_variants WHERE id = ? FOR KEY SHARE', [$variant->id]);
    DB::statement("SET LOCAL statement_timeout = '5s'");

    return $session;
}

/**
 * Removes what the second session committed. Runs after the test's transaction is rolled back,
 * which lets go of the locks the request took on those rows.
 */
function removeCommittedRows(): void
{
    $session = DB::connection('other');
    $session->rollBack(0);
    $session->statement('TRUNCATE users, categories CASCADE');
    DB::purge('other');
}

beforeEach(function () {
    Queue::fake();

    $this->store = Store::factory()->active()->create();
});

it('renames an option name on every variant, archived ones too, of a product that already has 3 names', function () {
    $product = productWithThreeOptionNames($this->store);

    $response = $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [['from' => 'Material', 'to' => 'Fabric']]]);

    $response->assertOk()
        ->assertJsonPath('data.id', $product->id)
        ->assertJsonCount(3, 'data.variants');
    expect(variantOptionsOf($product))->toEqual([
        [['Color' => 'Red', 'Size' => 'S', 'Fabric' => 'Cotton'], 'color:red|fabric:cotton|size:s'],
        [['Color' => 'Blue', 'Size' => 'M', 'Fabric' => 'Wool'], 'color:blue|fabric:wool|size:m'],
        [['Color' => 'Red', 'Size' => 'M', 'Fabric' => 'Cotton'], 'color:red|fabric:cotton|size:m'],
    ]);
    Queue::assertPushed(RevalidateStorefront::class, 1);
});

it('matches the old name ignoring case and surrounding spaces', function () {
    $product = Product::factory()->active()->for($this->store)->create();
    variantWithOptions($product, ['Material' => 'Cotton'], 'material:cotton');
    variantWithOptions($product, [' MATERIAL ' => 'Wool'], 'material:wool');

    $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [['from' => 'material', 'to' => 'Fabric']]])
        ->assertOk();

    expect(variantOptionsOf($product))->toEqual([
        [['Fabric' => 'Cotton'], 'fabric:cotton'],
        [['Fabric' => 'Wool'], 'fabric:wool'],
    ]);
});

it('changes only the case of a name', function () {
    $product = Product::factory()->active()->for($this->store)->create();
    variantWithOptions($product, ['color' => 'Red'], 'color:red');

    $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [['from' => 'color', 'to' => 'Color']]])
        ->assertOk();

    expect(variantOptionsOf($product))->toBe([[['Color' => 'Red'], 'color:red']]);
});

// The two variants mirror each other, so after the swap each one has the signature the other had.
it('swaps two names in one request', function () {
    $product = Product::factory()->active()->for($this->store)->create();
    variantWithOptions($product, ['Width' => '1', 'Depth' => '2'], 'depth:2|width:1');
    variantWithOptions($product, ['Width' => '2', 'Depth' => '1'], 'depth:1|width:2');

    $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [
            ['from' => 'Width', 'to' => 'Depth'],
            ['from' => 'Depth', 'to' => 'Width'],
        ]])
        ->assertOk();

    expect(variantOptionsOf($product))->toEqual([
        [['Depth' => '1', 'Width' => '2'], 'depth:1|width:2'],
        [['Depth' => '2', 'Width' => '1'], 'depth:2|width:1'],
    ]);
});

it('renames a name that only an archived variant carries', function () {
    $product = Product::factory()->active()->for($this->store)->create();
    variantWithOptions($product, ['Color' => 'Red'], 'color:red');
    variantWithOptions($product, ['Style' => 'Classic'], 'style:classic', isArchived: true);

    $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [['from' => 'Style', 'to' => 'Cut']]])
        ->assertOk();

    expect(variantOptionsOf($product))->toBe([
        [['Color' => 'Red'], 'color:red'],
        [['Cut' => 'Classic'], 'cut:classic'],
    ]);
});

it('answers 422 for a new name that only an archived variant carries', function () {
    $product = Product::factory()->active()->for($this->store)->create();
    variantWithOptions($product, ['Color' => 'Red'], 'color:red');
    variantWithOptions($product, ['Style' => 'Classic'], 'style:classic', isArchived: true);

    $response = $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [['from' => 'Color', 'to' => 'style']]]);

    $response->assertStatus(422)->assertJsonValidationErrors('renames.0.to');
    expect(variantOptionsOf($product)[0])->toBe([['Color' => 'Red'], 'color:red']);
});

it('answers 422 and renames nothing', function (array $renames, string $errorField) {
    $product = productWithThreeOptionNames($this->store);
    $before = variantOptionsOf($product);

    $response = $this->actingAs($this->store->owner)->postJson(optionRenameUrl($product->id), ['renames' => $renames]);

    $response->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors($errorField);
    expect(variantOptionsOf($product))->toBe($before);
    Queue::assertNothingPushed();
})->with([
    'no renames' => [[], 'renames'],
    'renames that are not a list' => [['first' => ['from' => 'Color', 'to' => 'Tone']], 'renames'],
    'more than 3 renames' => [array_map(fn (int $number) => ['from' => "Old {$number}", 'to' => "New {$number}"], range(1, 4)), 'renames'],
    'no from' => [[['to' => 'Tone']], 'renames.0.from'],
    'no to' => [[['from' => 'Color']], 'renames.0.to'],
    'from that is not text' => [[['from' => ['Color'], 'to' => 'Tone']], 'renames.0.from'],
    'a name the product does not have' => [[['from' => 'Color', 'to' => 'Tone'], ['from' => 'Style', 'to' => 'Cut']], 'renames.1.from'],
    'a new name the product already has' => [[['from' => 'Color', 'to' => ' SIZE ']], 'renames.0.to'],
    'from listed twice' => [[['from' => 'Color', 'to' => 'Tone'], ['from' => 'color', 'to' => 'Hue']], 'renames.1.from'],
    'to listed twice' => [[['from' => 'Color', 'to' => 'Tone'], ['from' => 'Size', 'to' => 'tone']], 'renames.1.to'],
    'to with a colon' => [[['from' => 'Color', 'to' => 'To:ne']], 'renames.0.to'],
    'to with a pipe' => [[['from' => 'Color', 'to' => 'To|ne']], 'renames.0.to'],
    'to longer than 50 characters' => [[['from' => 'Color', 'to' => str_repeat('a', 51)]], 'renames.0.to'],
    'to of only spaces' => [[['from' => 'Color', 'to' => '   ']], 'renames.0.to'],
]);

// With these values, a name of 50 characters and one of 46 make the signature 255 characters long.
it('accepts names that bring a signature to exactly 255 characters', function () {
    $product = productWithLongValues($this->store);

    $this->actingAs($this->store->owner)->postJson(optionRenameUrl($product->id), ['renames' => [
        ['from' => 'Color', 'to' => str_repeat('x', 50)],
        ['from' => 'Material', 'to' => str_repeat('y', 46)],
    ]])->assertOk();

    expect(mb_strlen(variantOptionsOf($product)[0][1]))->toBe(255);
});

it('answers 422 for names that would bring a signature to 256 characters', function () {
    $product = productWithLongValues($this->store);
    $before = variantOptionsOf($product);

    $response = $this->actingAs($this->store->owner)->postJson(optionRenameUrl($product->id), ['renames' => [
        ['from' => 'Color', 'to' => str_repeat('x', 50)],
        ['from' => 'Material', 'to' => str_repeat('y', 47)],
    ]]);

    $response->assertStatus(422)->assertJsonValidationErrors('renames.0.to');
    expect(variantOptionsOf($product))->toBe($before);
});

it("answers 404 for another store's product and renames nothing", function () {
    $product = productWithThreeOptionNames(Store::factory()->active()->create());
    $before = variantOptionsOf($product);

    $response = $this->actingAs($this->store->owner)
        ->postJson(optionRenameUrl($product->id), ['renames' => [['from' => 'Color', 'to' => 'Tone']]]);

    $response->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    expect(variantOptionsOf($product))->toBe($before);
});

it('answers 409 PRODUCT_BUSY after 3 tries while an order line holds a variant', function () {
    Sleep::fake();
    $variant = committedVariant();
    $this->beforeApplicationDestroyed(removeCommittedRows(...));
    $vendor = vendorOf($variant);
    lockAsAnOrderLineDoes($variant);

    $response = $this->actingAs($vendor)
        ->postJson(optionRenameUrl($variant->product_id), ['renames' => [['from' => 'Color', 'to' => 'Tone']]]);

    $response->assertStatus(409)->assertJsonPath('code', 'PRODUCT_BUSY');
    Sleep::assertSequence([Sleep::for(100)->milliseconds(), Sleep::for(100)->milliseconds()]);
    expect(variantOptionsOf(Product::query()->findOrFail($variant->product_id)))->toBe([[['Color' => 'Red'], 'color:red']]);
    Queue::assertNothingPushed();
});

it('renames once the lock is let go between two tries', function () {
    Sleep::fake();
    $variant = committedVariant();
    $this->beforeApplicationDestroyed(removeCommittedRows(...));
    $vendor = vendorOf($variant);
    $session = lockAsAnOrderLineDoes($variant);
    Sleep::whenFakingSleep(fn () => $session->rollBack());

    $response = $this->actingAs($vendor)
        ->postJson(optionRenameUrl($variant->product_id), ['renames' => [['from' => 'Color', 'to' => 'Tone']]]);

    $response->assertOk()->assertJsonPath('data.variants.0.options_signature', 'tone:red');
    Sleep::assertSleptTimes(1);
});
