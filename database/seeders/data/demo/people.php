<?php

/*
 * The people of the demo. The three logins are shown with their passwords on the sign-in page (the
 * frontend's demoAccounts.ts); their keys are their demo roles. The buyers of the demo store's
 * sample orders can't sign in. Orders name a person by their key here.
 */
return [
    'logins' => [
        'customer' => [
            'name' => 'Demo Customer',
            'email' => 'customer@commercehub.test',
            'password' => 'demo-customer-1',
            'address' => ['line1' => '8 Sample Street', 'city' => 'Cairo', 'postal_code' => '11511', 'country' => 'EG'],
        ],
        'vendor' => [
            'name' => 'Demo Vendor',
            'email' => 'vendor@commercehub.test',
            'password' => 'demo-vendor-1',
        ],
        'admin' => [
            'name' => 'Demo Admin',
            'email' => 'admin@commercehub.test',
            'password' => 'demo-admin-1',
        ],
    ],
    'buyers' => [
        'mona' => [
            'name' => 'Mona Hassan',
            'email' => 'mona.hassan@example.com',
            'address' => ['line1' => '14 Palm Lane', 'city' => 'Giza', 'postal_code' => '12611', 'country' => 'EG'],
        ],
        'omar' => [
            'name' => 'Omar Khaled',
            'email' => 'omar.khaled@example.com',
            'address' => ['line1' => '3 Harbor Road, Apt 5', 'city' => 'Alexandria', 'postal_code' => '21500', 'country' => 'EG'],
        ],
        'sara' => [
            'name' => 'Sara Nabil',
            'email' => 'sara.nabil@example.com',
            'address' => ['line1' => '27 Orchard Avenue', 'city' => 'Mansoura', 'postal_code' => '35511', 'country' => 'EG'],
        ],
        'youssef' => [
            'name' => 'Youssef Adel',
            'email' => 'youssef.adel@example.com',
            'address' => ['line1' => '52 Garden Walk', 'city' => 'Portland', 'postal_code' => '97205', 'country' => 'US'],
        ],
        'nour' => [
            'name' => 'Nour Ibrahim',
            'email' => 'nour.ibrahim@example.com',
            'address' => ['line1' => '6 Cedar Court', 'city' => 'Cairo', 'postal_code' => '11835', 'country' => 'EG'],
        ],
        'karim' => [
            'name' => 'Karim Mostafa',
            'email' => 'karim.mostafa@example.com',
            'address' => ['line1' => '19 Mill Street', 'city' => 'Leeds', 'postal_code' => 'LS1 4DY', 'country' => 'GB'],
        ],
    ],
];
