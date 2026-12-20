<?php

/*
 * Emails of the platform. The texts come from the frontend's build notes 24 (store emails).
 */

return [
    'account' => 'Your account',
    'portfolio_notice' => 'CommerceHub is a portfolio demo.',

    'reset_password' => [
        'subject' => 'Set a new password for CommerceHub',
        'preview' => 'The link works once, for :minutes minutes.',
        'heading' => 'Set a new password',
        'text' => 'Someone asked to reset the password of your CommerceHub account. If it was you, choose a new one.',
        'button' => 'Set a new password',
        'copy_link' => 'Button not working? Copy this address into your browser:',
        'facts' => "The link stays valid for :minutes minutes and works once. If it wasn't you, ignore this email. Your password stays the same.",
        'reason' => 'You get this email because someone asked to reset the password of this account.',
    ],

    'email_code' => [
        'subject' => 'Your CommerceHub verification code',
        'preview' => 'Enter the code within :minutes minutes.',
        'heading' => 'Verify your email',
        'text' => 'Enter this code on the Verify email page.',
        'expires' => 'The code expires after :minutes minutes.',
        'open_page' => 'Open the Verify email page:',
        'warning' => "Never share this code. If you didn't create an account, ignore this email.",
        'reason' => 'You get this email because this address was entered on CommerceHub.',
    ],
];
