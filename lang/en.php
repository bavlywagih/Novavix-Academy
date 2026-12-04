<?php

declare(strict_types=1);

return [
    'meta' => [
        'title'       => 'Novavix Academy — Learn. Build. Create.',
        'description' => 'An Arabic-first academy for programming and digital skills: practical courses, real projects, and verifiable certificates. Learn. Build. Create.',
    ],

    'common' => [
        'skip'          => 'Skip to content',
        'language'      => 'Language',
        'nav_label'     => 'Primary navigation',
        'menu'          => 'Menu',
        'theme_to_light' => 'Switch to light mode',
        'theme_to_dark'  => 'Switch to dark mode',
        'back_home'     => 'Back to home',
        'version'       => 'Version',
        'phase'         => 'Phase',
    ],

    'nav' => [
        'home'    => 'Home',
        'journey' => 'The journey',
        'values'  => 'Why Novavix',
        'status'  => 'System status',
    ],

    'home' => [
        'hero' => [
            'eyebrow' => 'Academy for programming & digital skills',
            'title_1' => 'Learn.',
            'title_2' => 'Build.',
            'title_3' => 'Create.',
            'lead'    => 'An Arabic-first learning platform that turns beginners into builders: a practical curriculum, real projects, and a clear path from the first line of code to the first certificate.',
            'cta'     => 'Explore the journey',
            'cta2'    => 'Why Novavix?',
            'points'  => [
                'Fully bilingual Arabic & English interface',
                'Light and dark themes across the site',
                'Certificates verifiable through a public link',
            ],
        ],

        'journey' => [
            'eyebrow' => 'The path',
            'title'   => 'One clear path, from zero to professional',
            'lead'    => 'Three connected stages: learn the fundamentals, build something real, then create work that opens doors.',
            'steps'   => [
                [
                    'title' => 'Learn',
                    'text'  => 'Solid fundamentals explained in plain Arabic: algorithms, interfaces, databases, and complete applications.',
                ],
                [
                    'title' => 'Build',
                    'text'  => 'Every stage ends with a real project you build yourself, reviewed by an instructor with direct feedback.',
                ],
                [
                    'title' => 'Create',
                    'text'  => 'Graduate with a portfolio and a verified certificate, then continue into the specialisation you choose.',
                ],
            ],
        ],

        'values' => [
            'eyebrow' => 'Why Novavix',
            'title'   => 'Education designed for outcomes, not consumption',
            'lead'    => 'Every detail is built around what you actually need to move from watching to making.',
            'items'   => [
                [
                    'title' => 'Practical curriculum',
                    'text'  => 'Every lesson ends with an actionable step, not just theory.',
                ],
                [
                    'title' => 'Real projects',
                    'text'  => 'You build work that resembles the job: interfaces, products, and databases.',
                ],
                [
                    'title' => 'Verified certificates',
                    'text'  => 'Each course ends with a certificate anyone can verify through a permanent public link.',
                ],
                [
                    'title' => 'Questions & community',
                    'text'  => 'Lesson questions and instructor reviews in one place.',
                ],
            ],
        ],

        'launch' => [
            'eyebrow' => 'Platform status',
            'title'   => 'We are building Novavix now',
            'lead'    => 'The site is in its technical foundation stage. Courses and learning paths will appear here at launch.',
            'pills'   => [
                'Infrastructure complete',
                'Brand identity ready',
                'Admin panel next',
            ],
            'note'    => 'This is the Phase 0 surface: no fake courses and no non-working buttons.',
            'dev'     => 'Open system diagnostics',
        ],
    ],

    'footer' => [
        'tagline'   => 'Learn. Build. Create.',
        'copyright' => '© :year Novavix Academy. All rights reserved.',
        'status'    => 'Version :version · Foundation phase',
        'note'      => 'An Arabic-first academy for programming and digital skills.',
    ],

    'errors' => [
        '404_title' => 'Page not found',
        '404_lead'  => 'The link you opened is incorrect or has moved.',
        '419_title' => 'Session expired',
        '419_lead'  => 'The security token has expired. Reload the page and try again.',
        '500_title' => 'Unexpected error',
        '500_lead'  => 'The request could not be completed. The error was logged and will be reviewed.',
        '500_debug' => 'Developer details',
    ],

    'skeleton' => [
        'title'     => 'Infrastructure diagnostics',
        'intro'     => 'A direct check of the core: PHP, database, locales, security, and writable paths.',
        'back'      => 'Back to home',
        'summary'   => 'Summary',
        'ok'        => 'OK',
        'warn'      => 'Warning',
        'fail'      => 'Failing',
        'check'     => 'Check',
        'value'     => 'Value',
        'status'    => 'Status',
        'csrf_test' => 'Run a CSRF round-trip test',
        'csrf_ok'   => 'The CSRF token was validated successfully.',
        'csrf_note' => 'The test fails when the session or token is invalid.',
        'dev_note'  => 'This page is only available while debug mode is on.',
        'groups'    => [
            'runtime'  => 'Runtime & extensions',
            'database' => 'Database',
            'i18n'     => 'Locales & routing',
            'security' => 'Security',
            'app'      => 'Application & files',
        ],
    ],
];
