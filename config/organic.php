<?php

declare(strict_types=1);

return [
    'identities' => [
        'jj' => ['name' => 'John James', 'email' => 'jj@elonara.com'],
    ],
    'accounts' => [
        'jj-bluesky' => ['identity' => 'jj', 'secret_prefix' => 'JJ_BSKY'],
    ],
    'campaigns' => [
        'payment-delay' => [
            'account' => 'jj-bluesky',
            'url' => 'https://ljholiday.com/',
            'posts' => [
                'timing' => 'Try moving every customer payment back 30 days while keeping payroll on time. Which month runs short first? Explore payment delays with our cash flow calculator.',
                'buffer' => 'To estimate your cash buffer, find the lowest projected balance before your invoices clear. Try a slower payment schedule in our calculator.',
            ],
        ],
        'first-wholesale-order' => [
            'account' => 'jj-bluesky',
            'url' => 'https://shelfpress.ljholiday.com/editor',
            'posts' => [
                'sku' => 'Give each glaze a code. Use the same code on your line sheet and order form so shops can reorder easily. Try Shelfpress free.',
                'minimum' => 'Can buyers mix colors to meet your minimum? Spell it out on your line sheet. Create one with our free Shelfpress editor.',
            ],
        ],
        'document-creative-process' => [
            'account' => 'jj-bluesky',
            'url' => 'https://provenancedisclosure.com/',
            'posts' => [
                'process' => 'What did you create yourself? Which tools did you use? Record the answers while the work is fresh with our Provenance Disclosure tool.',
                'versions' => 'When you revise a project, does your disclosure still describe the version you deliver? Review it with our Provenance Disclosure tool.',
            ],
        ],
    ],
];
