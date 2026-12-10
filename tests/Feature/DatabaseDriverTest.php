<?php

use Illuminate\Support\Facades\DB;

test('the test suite uses the pgsql database driver', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
});
