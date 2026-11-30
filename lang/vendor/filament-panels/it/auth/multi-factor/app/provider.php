<?php

// Override completo delle traduzioni IT del provider TOTP (Laravel NON fa
// merge parziale dei file lang vendor: qui ogni chiave del file vendor deve
// essere replicata, altrimenti ricade sull'inglese). Allinea il vocabolario
// alla terminologia dell'app — "app authenticator", "codice di recupero",
// "Attiva/Disattiva" — usata da wizard e modali MFA (#76).
//
// Chiave APP-SPECIFICA (fuori dal file vendor): management_schema.actions.
// below_content_inactive — testo dell'empty state quando la MFA non è
// attiva; la chiave vendor below_content resta per lo stato attivo. Il
// provider app-space (PawDeskAppAuthentication::getManagementSchemaComponents)
// sceglie la chiave in base allo stato (#76).

return [

    'management_schema' => [

        'actions' => [

            'label' => 'App authenticator',

            // Stato attivo: come funziona il secondo fattore e che ruolo
            // hanno i codici di recupero già consegnati.
            'below_content' => 'Ogni accesso chiede anche il codice a tempo dalla tua app authenticator: se non puoi usare l\'app, entra con uno dei tuoi codici di recupero.',

            // Stato inattivo (chiave app, non nel file vendor): empty state
            // opt-in — cosa succede senza MFA e cosa si ottiene attivandola,
            // senza allarmismi; stessa terminologia del banner dashboard
            // ("casella email", "autenticazione a due fattori") (#76).
            'below_content_inactive' => 'Attivandola, oltre al link inviato alla tua casella email ti verrà chiesto anche il codice a tempo dalla tua app authenticator: una casella compromessa da sola non basterà più per accedere. Al termine ricevi dei codici di recupero da conservare al sicuro.',

            'messages' => [
                'enabled' => 'Attiva',
                // "Non attiva" (stato) e non "Disattivata" (azione mai
                // compiuta): è MFA opt-in e il badge non deve suggerire una
                // perdita. I verbi restano sui pulsanti: Attiva/Disattiva.
                'disabled' => 'Non attiva',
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
