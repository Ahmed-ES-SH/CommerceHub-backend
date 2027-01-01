<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Symfony\Component\Mime\Email;

require_once __DIR__.'/helpers.php';

/*
 * What the order and store emails say (frontend build notes 23 and 24).
 */

beforeEach(fn () => config(['app.frontend_url' => 'https://shop.test']));

/**
 * The confirmation of an order of those shoppers, after the changes to its row and lines.
 */
function confirmationOf(Order $order, array $payment = []): Email
{
    deliverPaidSession($order, sessionChanges: ['amount_total' => $order->grand_total_cents, ...$payment]);

    return sentEmail();
}

/**
 * A waiting store of the build notes, approved or rejected.
 *
 * @param  array<string, mixed>  $attributes
 */
function reviewedEmail(array $attributes, StoreStatus $answer, ?string $reason = null, string $language = 'en'): Email
{
    $store = Store::factory()->pending()->for(User::factory()->create(['name' => 'Nadia Farouk', 'locale' => $language]), 'owner')
        ->create(['name' => 'Petal and Pumice', 'slug' => 'petal-and-pumice', ...$attributes]);
    forgetSentEmails();
    reviewStore($store, $answer, $reason);

    return sentEmail();
}

/**
 * Mail apps recolor a cell that names only one of its colors, and most can't show pictures from us.
 */
function expectMailAppSafe(Email $email): void
{
    $html = $email->getHtmlBody();
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8">'.$html, LIBXML_NOERROR);

    foreach ($document->getElementsByTagName('td') as $cell) {
        expect($cell->getAttribute('style'))->toMatch('/(?<![-\w])color:/')->toContain('background-color:');
    }

    expect($html)->not->toContain('<img', 'background-image')
        ->and(strlen($html))->toBeLessThan(100_000);
}

describe('the five versions of the refund email', function () {
    it('says why the money went back', function (string $reason, string $language, string $subject, string $heading, string $why, string $label, string $ended) {
        $shopper = User::factory()->create(['name' => 'Nour Adel', 'locale' => $language]);
        $order = refundingOrder($reason, $shopper);
        $refunded = $reason === 'AMOUNT_MISMATCH' ? 11900 : 12900;

        reportRefund($order, changes: ['amount' => $refunded]);

        $email = sentEmail();
        expect($email->getSubject())->toBe(sprintf($subject, $order->number))
            ->and($email->getTextBody())->toStartWith($heading)->toContain($why, $ended, 'Nour')
            ->and(visibleText($email))->toContain($label, $heading, $why, $ended)
            // No Stripe id, reason code or admin's name.
            ->and($email->getTextBody().$email->getHtmlBody())->not->toContain('re_secret', 'pi_test', 'cs_test', 'evt_', $reason, 'Adel Adminson');
        expectMailAppSafe($email);
    })->with([
        'customer' => ['CUSTOMER_CANCELLED', 'en', 'Order %s is cancelled and refunded', 'Your order is cancelled and refunded', 'You cancelled this order before Copper Kettle started processing it.', 'Order cancelled', 'Cancelled'],
        'store' => ['VENDOR_CANCELLED', 'en', 'Order %s is cancelled and refunded', 'Copper Kettle cancelled your order', 'Copper Kettle cancelled this order before processing it. You get the full amount back.', 'Order cancelled', 'Cancelled'],
        'CommerceHub' => ['ADMIN_CANCELLED', 'en', 'Order %s is cancelled and refunded', 'We cancelled your order', 'The CommerceHub team cancelled this order before it was processed. You get the full amount back.', 'Order cancelled', 'Cancelled'],
        'late payment' => ['ORDER_NOT_PAYABLE', 'en', 'We refunded your payment for %s', 'Your payment arrived too late', "Your order had already expired when the payment arrived, so we couldn't accept it.", 'Payment refunded', 'Expired'],
        'wrong amount' => ['AMOUNT_MISMATCH', 'en', 'We refunded your payment for %s', "We couldn't accept your payment", 'You paid $119.00, but the order total was $129.00. We cancelled the order and sent your payment back.', 'Payment refunded', 'Cancelled'],
        'customer, Arabic' => ['CUSTOMER_CANCELLED', 'ar', 'تم إلغاء طلبك %s وإعادة المبلغ', 'تم إلغاء طلبك وإعادة المبلغ', 'ألغيت هذا الطلب قبل أن يبدأ Copper Kettle تجهيزه.', 'طلب ملغى', 'تاريخ الإلغاء'],
        'store, Arabic' => ['VENDOR_CANCELLED', 'ar', 'تم إلغاء طلبك %s وإعادة المبلغ', 'ألغى Copper Kettle طلبك', 'ألغى Copper Kettle هذا الطلب قبل تجهيزه. أعدنا إليك المبلغ كاملًا.', 'طلب ملغى', 'تاريخ الإلغاء'],
        'CommerceHub, Arabic' => ['ADMIN_CANCELLED', 'ar', 'تم إلغاء طلبك %s وإعادة المبلغ', 'ألغينا طلبك', 'ألغى فريق CommerceHub هذا الطلب قبل تجهيزه. أعدنا إليك المبلغ كاملًا.', 'طلب ملغى', 'تاريخ الإلغاء'],
        'late payment, Arabic' => ['ORDER_NOT_PAYABLE', 'ar', 'أعدنا دفعتك عن الطلب %s', 'وصلت دفعتك متأخرة', 'كانت مهلة طلبك قد انتهت عندما وصلت الدفعة، فلم نتمكن من قبولها.', 'دفعة مُستردة', 'انتهت المهلة'],
        'wrong amount, Arabic' => ['AMOUNT_MISMATCH', 'ar', 'أعدنا دفعتك عن الطلب %s', 'لم نتمكن من قبول دفعتك', 'دفعت 119.00 US$، لكن إجمالي الطلب كان 129.00 US$. ألغينا الطلب وأعدنا دفعتك.', 'دفعة مُستردة', 'تاريخ الإلغاء'],
    ]);

    it('gives the refunded amount in its own currency, and the order total beside it when they differ', function (string $reason, array $payment, array $refund, string $amount, string $lastLines) {
        $order = refundingOrder($reason, User::factory()->create(), payment: $payment);

        reportRefund($order, changes: $refund);

        $email = sentEmail();
        expect($email->getTextBody())->toContain("Refunded in full: {$amount}", $lastLines)
            ->and(visibleText($email))->toContain("Refunded in full {$amount}");
    })->with([
        'the order total' => ['CUSTOMER_CANCELLED', [], [], '$129.00', "Tax (14%): $14.00\nRefunded: $129.00"],
        'a wrong amount' => ['AMOUNT_MISMATCH', [], ['amount' => 11900], '$119.00', "Order total: $129.00\nYou paid, and we refunded: $119.00"],
        'a wrong currency' => ['AMOUNT_MISMATCH', ['currency' => 'eur', 'amount_total' => 12900], ['currency' => 'eur'], 'EUR 129.00', "Order total: $129.00\nYou paid, and we refunded: EUR 129.00"],
        'a late payment of another amount' => ['ORDER_NOT_PAYABLE', ['amount_total' => 12901], ['amount' => 12901], '$129.01', "Order total: $129.00\nYou paid, and we refunded: $129.01"],
    ]);

    it('offers the store again only while it can sell', function (string $storeStatus, bool $isOffered) {
        $order = refundingOrder('ADMIN_CANCELLED', User::factory()->create());
        $order->store->forceFill(['status' => $storeStatus])->save();

        reportRefund($order);

        $email = sentEmail();
        expect(str_contains($email->getTextBody(), 'Want it after all?'))->toBe($isOffered)
            ->and(str_contains($email->getHtmlBody(), "/en/s/{$order->store->slug}"))->toBe($isOffered);
    })->with([
        'an open store' => ['active', true],
        'a suspended store' => ['suspended', false],
    ]);

    it('says what became of the coupon', function (string $reason, ?Closure $later, ?string $line) {
        $store = copperKettle();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'KILN10', 'used_count' => 1]);
        $order = refundingOrder($reason, User::factory()->create(), [
            'store_id' => $store->id, 'coupon_id' => $coupon->id, 'coupon_code' => 'KILN10',
        ]);
        $later?->__invoke($order, $coupon);

        reportRefund($order, changes: $reason === 'AMOUNT_MISMATCH' ? ['amount' => 11900] : []);

        $text = sentEmail()->getTextBody();

        if ($line === null) {
            expect($text)->not->toContain('KILN10 can', 'coupon KILN10');
        } else {
            expect($text)->toContain($line);
        }
    })->with([
        'cancelled' => ['CUSTOMER_CANCELLED', null, "Your coupon KILN10 can't be used again."],
        'wrong amount' => ['AMOUNT_MISMATCH', null, "Your coupon KILN10 can't be used again."],
        'late payment' => ['ORDER_NOT_PAYABLE', null, 'You can use your coupon KILN10 again.'],
        'late payment, used on a newer order' => ['ORDER_NOT_PAYABLE', fn () => function (Order $order, Coupon $coupon) {
            Order::factory()->paid()->create(['user_id' => $order->user_id, 'store_id' => $order->store_id, 'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);
        }, null],
        'late payment, coupon used up since' => ['ORDER_NOT_PAYABLE', fn () => function (Order $order, Coupon $coupon) {
            $coupon->update(['usage_limit' => 1]);
        }, null],
        'late payment, coupon switched off since' => ['ORDER_NOT_PAYABLE', fn () => function (Order $order, Coupon $coupon) {
            $coupon->update(['is_active' => false]);
        }, null],
    ]);

    it('says a delayed refund is still owed, and that a late payment\'s order had expired', function (string $reason, string $language, string $sentence, string $stillOwed) {
        $order = refundingOrder($reason, User::factory()->create(['locale' => $language]));

        reportRefund($order, 'failed');

        $email = sentEmail();
        $isArabic = $language === 'ar';
        expect($email->getTextBody())->toContain($sentence, $isArabic ? "{$stillOwed}: 129.00 US$" : "{$stillOwed}: $129.00")
            ->and(visibleText($email))->toContain($sentence, $isArabic ? "{$stillOwed} 129.00 US$" : "{$stillOwed} $129.00")
            // Neither the refund nor the bank's days are promised.
            ->and($email->getTextBody())->not->toContain('5 to 10', '5 إلى 10', 'Refunded:', 'المبلغ المُعاد');
        expectMailAppSafe($email);
    })->with([
        'cancelled' => ['CUSTOMER_CANCELLED', 'en', "Your order is cancelled, but the refund of $129.00 didn't go through.", 'Still owed to you'],
        'cancelled, Arabic' => ['CUSTOMER_CANCELLED', 'ar', 'تم إلغاء طلبك، لكن استرداد 129.00 US$ لم يكتمل.', 'ما زال مستحقًا لك'],
        'late payment' => ['ORDER_NOT_PAYABLE', 'en', "Your payment arrived after your order had expired, but the refund of $129.00 didn't go through.", 'Still owed to you'],
        'late payment, Arabic' => ['ORDER_NOT_PAYABLE', 'ar', 'وصلت دفعتك بعد انتهاء مهلة طلبك، لكن استرداد 129.00 US$ لم يكتمل.', 'ما زال مستحقًا لك'],
    ]);
});

describe('the order confirmation', function () {
    it('writes the receipt and the address from the order', function () {
        $store = copperKettle();
        $order = orderOf(User::factory()->create(['name' => 'Mona Hassan']), [
            'store_id' => $store->id, 'coupon_id' => Coupon::factory()->for($store)->create(['code' => 'KILN10'])->id,
            'discount_cents' => 1000, 'coupon_code' => 'KILN10', 'shipping_cents' => 0, 'tax_cents' => 1260, 'grand_total_cents' => 10260,
            'shipping_address' => ['recipient_name' => 'Mona Hassan', 'line1' => '12 Harbour Street', 'city' => 'Alexandria', 'postal_code' => '21500', 'country' => 'EG', 'phone' => '+20 100 000 0000'],
        ]);

        $email = confirmationOf($order);

        $date = $order->created_at->format('M j, Y');
        expect($email->getTextBody())->toContain(
            'Thanks, Mona. Copper Kettle has your order and will pack it for shipping.',
            "Order number: {$order->number}\nDate: {$date}\nPayment: Paid",
            "COPPER KETTLE\n2 x Speckled stoneware mug, 350 ml, $50.00 each: $100.00\n",
            "Subtotal: $100.00\nDiscount (KILN10): −$10.00\nShipping: Free\nTax (14%): $12.60\nTotal: $102.60",
            "Shipping to\nMona Hassan\n12 Harbour Street\nAlexandria 21500\nEgypt\n+20 100 000 0000\n\nWhat happens next",
        )->and(visibleText($email))->toContain('Discount (KILN10) −$10.00', 'Shipping Free', '12 Harbour Street Alexandria 21500 Egypt');
    });

    it('writes it in Arabic with the names and the coupon code in their own direction', function () {
        $store = copperKettle();
        $order = orderOf(User::factory()->create(['name' => 'عبد الرحمن علي', 'locale' => 'ar']), [
            'store_id' => $store->id, 'coupon_id' => Coupon::factory()->for($store)->create(['code' => 'KILN-10'])->id,
            'coupon_code' => 'KILN-10', 'discount_cents' => 1000, 'grand_total_cents' => 11900,
        ]);

        $email = confirmationOf($order);

        expect($email->getTextBody())->toContain(
            'شكرًا يا عبد الرحمن علي. وصل طلبك إلى Copper Kettle، وسيجهّزه للشحن.',
            '2 × Speckled stoneware mug, 350 ml، سعر القطعة 50.00 US$: 100.00 US$',
            'الخصم (KILN-10): −10.00 US$',
            'الإجمالي: 119.00 US$',
        )->and($email->getHtmlBody())->toContain('<span dir="ltr">Copper Kettle</span>', '<span dir="rtl">عبد الرحمن علي</span>', 'الخصم (<span dir="ltr">KILN-10</span>)');
        expectMailAppSafe($email);
    });

    it('says in both parts that the demo store deletes its orders, and no other store does', function (string $language, bool $isDemoStore, string $line) {
        $store = copperKettle(['is_demo' => $isDemoStore]);

        $email = confirmationOf(orderOf(User::factory()->create(['locale' => $language]), ['store_id' => $store->id]));

        expect(str_contains($email->getTextBody(), $line))->toBe($isDemoStore)
            ->and(str_contains(visibleText($email), $line))->toBe($isDemoStore);
    })->with([
        'demo store, English' => ['en', true, 'This is the demo store. Its orders are deleted every night.'],
        'demo store, Arabic' => ['ar', true, 'هذا هو المتجر التجريبي. تُحذف طلباته كل ليلة.'],
        'another store, English' => ['en', false, 'This is the demo store.'],
        'another store, Arabic' => ['ar', false, 'هذا هو المتجر التجريبي.'],
    ]);

    it('shows every line of a long order and stays short enough for Gmail', function () {
        $order = orderOf(User::factory()->create());
        OrderItem::factory()->count(39)->for($order)->sequence(fn ($line) => ['product_name' => "Bowl number {$line->index}"])->create();

        $email = confirmationOf($order);

        expect($email->getTextBody())->toContain('Speckled stoneware mug', 'Bowl number 0,', 'Bowl number 38,');
        expect($email->getHtmlBody())->toContain('Bowl number 38');
        expectMailAppSafe($email);
    });

    it('escapes what people wrote in HTML and leaves it as written in text', function () {
        $order = orderOf(User::factory()->create(['name' => '<u>Mo</u>']), ['store_id' => copperKettle(['name' => '<b>Kettle</b> & "Co"'])->id]);
        $order->items()->update(['product_name' => '<i>Mug</i> & "spoon"']);

        $email = confirmationOf($order);

        expect($email->getHtmlBody())->not->toContain('<u>Mo', '<b>Kettle', '<i>Mug', '&amp;amp;', '&amp;lt;')
            ->toContain('&lt;b&gt;Kettle&lt;/b&gt; &amp; &quot;Co&quot;', '&lt;i&gt;Mug&lt;/i&gt;', '&lt;u&gt;Mo&lt;/u&gt;')
            ->and($email->getTextBody())->toContain('<B>KETTLE</B> & "CO"', '<i>Mug</i> & "spoon"', 'Thanks, <u>Mo</u>. <b>Kettle</b> & "Co" has your order');
    });
});

describe('the store approved email', function () {
    it('asks only for what is still missing', function (string $language, bool $hasProducts, ?string $logo, string $title, string $preview, array $present, array $absent) {
        $store = Store::factory()->pending()->for(User::factory()->create(['locale' => $language]), 'owner')->create(['logo_object_key' => $logo]);

        if ($hasProducts) {
            Product::factory()->for($store)->create();
        }

        forgetSentEmails();
        reviewStore($store, StoreStatus::Active);

        $email = sentEmail();
        expect($email->getTextBody())->toContain($title, ...$present)->not->toContain(...$absent)
            ->and(visibleText($email))->toContain($title)->not->toContain(...$absent)
            // The line a mail app shows beside the subject counts the same steps.
            ->and($email->getHtmlBody())->toContain(">{$preview}</div>");
        expectMailAppSafe($email);
    })->with([
        'a new store' => ['en', false, null, 'Your first three steps', 'Your store was approved. Here are your first three steps.', ['1. Add your first product.', '2. Add your logo.', '3. Build your landing page.', '/en/vendor/products/new'], ['Check your products']],
        'with products' => ['en', true, null, 'Your first three steps', 'Your store was approved. Here are your first three steps.', ['1. Check your products.', '2. Add your logo.'], ['Add your first product']],
        'with a logo' => ['en', true, 'stores/1/0f0f0f0f-0f0f-4f0f-8f0f-0f0f0f0f0f0f', 'Your first two steps', 'Your store was approved. Here are your first two steps.', ['1. Check your products.', '2. Build your landing page.'], ['Add your logo', '3. ']],
        'a new store, Arabic' => ['ar', false, null, 'أول ثلاث خطوات', 'تمت الموافقة على متجرك. إليك أول ثلاث خطوات.', ['1. ', '3. '], ['أول خطوتين']],
        'with a logo, Arabic' => ['ar', true, 'stores/1/0f0f0f0f-0f0f-4f0f-8f0f-0f0f0f0f0f0f', 'أول خطوتين', 'تمت الموافقة على متجرك. إليك أول خطوتين.', ['1. ', '2. '], ['3. ']],
    ]);

    it('shows the store and how its owner gets paid, from the settings', function () {
        config(['commerce.platform_fee_bps' => 750, 'commerce.vendor_funds_hold_days' => 14]);

        $email = reviewedEmail(['description' => 'Small-batch soaps.'], StoreStatus::Active);

        expect($email->getTextBody())->toContain(
            'Good news, Nadia. We approved Petal and Pumice. Shoppers can visit it and buy from it now.',
            '7.5%: our fee on each sale, before tax and shipping.',
            '14 days: your share of each sale stays on hold.',
        )->and(visibleText($email))->toContain('Small-batch soaps.', '/s/petal-and-pumice', 'Your window is ready for its first product.', 'PA');
    });

    it('sets the name of a store that chose no typeface in the site\'s own, without a deprecation', function (array $theme) {
        // Laravel drops deprecations in tests unless a test asks for them.
        $this->withoutDeprecationHandling();

        $email = reviewedEmail(['theme' => $theme], StoreStatus::Active);

        expect($email->getHtmlBody())->toContain("font-family: 'Courier Prime', 'Courier New', monospace");
    })->with([
        'no theme' => [[]],
        'a color only' => [['primary_color' => '#c8461e']],
    ]);

    it('writes it in Arabic', function () {
        $email = reviewedEmail([], StoreStatus::Active, language: 'ar');

        expect($email->getTextBody())->toContain('خبر سار يا Nadia. وافقنا على متجرك Petal and Pumice.', '5%: عمولتنا على كل عملية بيع', '7 أيام: تبقى حصتك', '1. أضِف أول منتج.');
        expectMailAppSafe($email);
    });
});

describe('the store rejected email', function () {
    it('gives the admin\'s reason as written, with its lines and its own direction', function (string $language, string $reason, string $direction) {
        $email = reviewedEmail(['description' => null], StoreStatus::Rejected, $reason, $language);

        [$first, $second] = explode("\n", $reason);
        expect($email->getTextBody())->toContain($reason)
            ->and($email->getHtmlBody())->toMatch('/<p dir="'.$direction.'"[^>]*>'.preg_quote($first, '/').'<br \/>\s*'.preg_quote($second, '/').'<\/p>/u')
            ->and($email->getTextBody().$email->getHtmlBody())->not->toContain('Adel Adminson');
        expectMailAppSafe($email);
    })->with([
        'Arabic reason in an English email' => ['en', "الوصف ناقص.\nأضف منتجاتك.", 'rtl'],
        'English reason in an Arabic email' => ['ar', "The description is missing.\nSay what you sell.", 'ltr'],
    ]);

    it('says an empty description was not filled in', function (string $language, string $line) {
        $email = reviewedEmail(['description' => null], StoreStatus::Rejected, 'Say what you sell.', $language);

        expect($email->getTextBody())->toContain($line)
            ->and(visibleText($email))->toContain(explode(': ', $line)[1]);
    })->with([
        'English' => ['en', 'Description: Not filled in'],
        'Arabic' => ['ar', 'الوصف: لم يُكتب'],
    ]);

    it('escapes the reason and the description in HTML only', function () {
        $email = reviewedEmail(['description' => '<em>Soap</em> & more'], StoreStatus::Rejected, '<script>alert("x")</script>');

        expect($email->getHtmlBody())->not->toContain('<script>', '<em>')
            ->toContain('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', '&lt;em&gt;Soap&lt;/em&gt; &amp; more')
            ->and($email->getTextBody())->toContain('"<script>alert("x")</script>"', 'Description: <em>Soap</em> & more');
    });
});
