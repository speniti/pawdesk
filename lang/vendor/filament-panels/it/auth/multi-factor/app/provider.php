<?php

// Override completo delle traduzioni IT del provider TOTP (Laravel NON fa
// merge parziale dei file lang vendor: qui ogni chiave del file vendor deve
// essere replicata, altrimenti ricade sull'inglese). Allinea il vocabolario
// alla terminologia dell'app — "app authenticator", "codice di recupero",
// "Attiva/Disattiva" — usata da wizard e modali MFA (#76).

return [

    'management_schema' => [

        'actions' => [

            'label' => 'App authenticator',

            'below_content' => 'Utilizza un\'app sicura per generare un codice temporaneo per la verifica dell\'accesso.',

            'messages' => [
                'enabled' => 'Attiva',
                'disabled' => 'Disattivata',
            ],

        ],

    ],

    'login_form' => [

        'label' => 'Usa un codice dalla tua app authenticator',

        'code' => [

            'label' => 'Codice della tua app authenticator',

            'validation_attribute' => 'codice di verifica',

            'actions' => [

                'use_recovery_code' => [
                    'label' => 'Usa un codice di recupero',
                ],

            ],

            'messages' => [

                'invalid' => 'Il codice non è valido. Riprova.',

            ],

        ],

        'recovery_code' => [

            'label' => 'Oppure, inserisci un codice di recupero',

            'validation_attribute' => 'codice di recupero',

            'messages' => [

                'invalid' => 'Codice di recupero non valido.',

            ],

        ],

    ],

];
