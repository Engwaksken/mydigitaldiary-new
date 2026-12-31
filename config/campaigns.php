<?php

/*
| Starting text for each Admin > Email Campaigns type. Admins edit a copy on
| the campaign itself. The unsubscribe link is always added to the footer.
| A line holding only a link placeholder becomes a button.
*/
return [
    'types' => [
        'recruitment' => [
            'label' => 'Ask for interest',
            'description' => 'Invite users to join the Android closed test and confirm their Google account email.',
            'icon' => 'fa-solid fa-hand',
            'subject' => 'Join the My Digital Diary Android testing programme',
            'body' => <<<'TEXT'
Dear {{first_name}},

Thank you for being part of {{app_name}}. We have made our Android app available through Google Play's closed testing programme and would like to invite you to try it before the public launch.

Use the app to manage your daily plans, personal goals, budgets, expenses and more. If you would like to take part, please confirm your interest and the Google account email you use on your Android phone:

{{interest_url}}

Taking part is voluntary. Your confirmed email will be added to the authorised tester list on Google Play so you can access the test. We will send installation instructions once your access is ready.

Thank you for supporting {{app_name}}.
Questions? Write to {{support_email}}
TEXT,
        ],
        'test_invite' => [
            'label' => 'Closed test invitation',
            'description' => 'Send joining steps to confirmed testers already on your Play Console list.',
            'icon' => 'fa-brands fa-google-play',
            'subject' => 'Your invitation to test My Digital Diary on Google Play',
            'body' => <<<'TEXT'
Dear {{first_name}},

You are invited to try the {{app_name}} Android app through our closed testing programme.

1. Open the link below using the Google account you confirmed.
2. Select the option to join the testing programme.
3. Follow Google Play's instructions to install the app.
4. Sign in to {{app_name}} with your existing account.
5. Explore the features regularly and stay in the test for at least 14 days in a row.

{{test_opt_in_url}}

Please share honest feedback at {{feedback_url}} and leave out any private diary or financial details.

If you cannot install the app, check that Google Play is using the email you confirmed. Taking part is voluntary.

Thank you for helping us improve before the public launch.
Questions? Write to {{support_email}}
TEXT,
        ],
        'reminder' => [
            'label' => 'Tester reminder',
            'description' => 'Nudge confirmed testers on your Play Console list to join, keep using the app and send feedback.',
            'icon' => 'fa-solid fa-bell',
            'subject' => 'Help us improve My Digital Diary',
            'body' => <<<'TEXT'
Dear {{first_name}},

Thank you for your interest in testing {{app_name}}. If you have not joined yet, use the link below with your confirmed Google account:

{{test_opt_in_url}}

If you have already joined, keep using the app as part of your normal routine, try other features and tell us about any problems at {{feedback_url}}. Please stay in the test for the full testing period.

Thank you!
Questions? Write to {{support_email}}
TEXT,
        ],
        'release_update' => [
            'label' => 'Release update',
            'description' => 'Tell users what changed in a new version.',
            'icon' => 'fa-solid fa-code-branch',
            'subject' => 'What is new in My Digital Diary',
            'body' => <<<'TEXT'
Dear {{first_name}},

We have released an update to {{app_name}}. Here is what changed:

- (Describe the first improvement)

Tell us what you think at {{feedback_url}}.

Questions? Write to {{support_email}}
TEXT,
        ],
        'public_launch' => [
            'label' => 'Public launch',
            'description' => 'Announce the public release. Locked until Settings says the app is live on Google Play.',
            'icon' => 'fa-solid fa-rocket',
            'subject' => 'My Digital Diary is now available on Google Play',
            'body' => <<<'TEXT'
Dear {{first_name}},

{{app_name}} is now publicly available for Android. Download it, sign in with your existing account and start organising your goals, budget, tasks and daily life.

{{public_store_url}}

Thank you for being part of our community.
Questions? Write to {{support_email}}
TEXT,
        ],
    ],

    // Wording that replaces the above while testers get access through a Google Group.
    'google_group_types' => [
        'recruitment' => [
            'body' => <<<'TEXT'
Dear {{first_name}},

Thank you for being part of {{app_name}}. We have made our Android app available through Google Play's closed testing programme and would like to invite you to try it before the public launch.

Use the app to manage your daily plans, personal goals, budgets, expenses and more. If you would like to take part, please confirm your interest and the Google account email you use on your Android phone:

{{interest_url}}

Taking part is voluntary. The page will then show you how to join our testers' Google Group and install the app.

Thank you for supporting {{app_name}}.
Questions? Write to {{support_email}}
TEXT,
        ],
        'test_invite' => [
            'description' => 'Send the Google Group and installing steps to people who agreed to test.',
            'body' => <<<'TEXT'
Dear {{first_name}},

You are invited to try the {{app_name}} Android app through our closed testing programme. Please use the Google account you confirmed for every step.

1. Join our testers' Google Group:

{{tester_group_url}}

2. Then open the test and select the option to join:

{{test_opt_in_url}}

3. Follow Google Play's instructions to install the app, and sign in to {{app_name}} with your existing account.
4. Explore the features regularly and stay in the test for at least 14 days in a row.

Please share honest feedback at {{feedback_url}} and leave out any private diary or financial details.

If the test does not open, check that you joined the group with the same Google account that Google Play uses on your phone. Taking part is voluntary.

Thank you for helping us improve before the public launch.
Questions? Write to {{support_email}}
TEXT,
        ],
        'reminder' => [
            'description' => 'Nudge people who agreed to test to join, keep using the app and send feedback.',
            'body' => <<<'TEXT'
Dear {{first_name}},

Thank you for your interest in testing {{app_name}}. If you have not joined yet, first join our testers' Google Group with your confirmed Google account:

{{tester_group_url}}

Then open the test and choose to join:

{{test_opt_in_url}}

If you have already joined, keep using the app as part of your normal routine, try other features and tell us about any problems at {{feedback_url}}. Please stay in the group and the test for the full testing period.

Thank you!
Questions? Write to {{support_email}}
TEXT,
        ],
    ],

    // Placeholder => button text when it stands on a line of its own.
    'placeholders' => [
        'first_name' => null,
        'app_name' => null,
        'support_email' => null,
        'interest_url' => 'Confirm my interest',
        'tester_group_url' => 'Join the testers group',
        'test_opt_in_url' => 'Join the test',
        'feedback_url' => 'Send feedback',
        'public_store_url' => 'Get it on Google Play',
    ],
];
