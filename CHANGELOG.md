# Changelog

Tutte le modifiche notevoli al progetto sono documentate in questo file.

## v1.0.0 - 2026-12-30

Prima release ufficiale di PawDesk — sistema di gestione per saloni di toelettatura (Laravel 13 + Filament 5, multi-tenant).

Otto mesi di sviluppo (maggio–dicembre 2026, 125 commit, 121 pull request): anagrafiche clienti/pet, calendario appuntamenti con slot, trattamenti automatici, fatturato, notifiche SMS/email per tenant, MFA TOTP, guardie GDPR e snapshot notturni crittografati. In produzione su Dokploy.

### 🚀 New Features

- #37 Customer CRUD resource with Mapbox geocoder
- #38 Pet CRUD Filament resource with code review improvements
- #39 Add customer detail page with infolist, pets relation manager, and stats widget
- #40 Add pet detail page with infolist, stats, and aligned resource patterns
- #41 feat: Service CRUD & Pricing
- #42 feat: Salon Hours & Slot Settings
- #43 feat: Notification credentials settings
- #44 feat: Calendar widget for appointment scheduling
- #45 feat: Appointment CRUD with status workflow
- #46 feat: Appointment price & duration calculation
- #49 feat: Mailgun email channel for per-tenant notifications
- #50 feat: Vonage SMS channel for per-tenant notifications
- #51 feat: automatic 24h/1h appointment reminders
- #52 feat: automatic treatment generation on appointment completion
- #53 feat: treatment history views
- #54 feat: minimal dashboard with info widgets
- #55 feat: passwordless magic link login
- #56 feat: public privacy policy with sending action and custom panel theme
- #58 feat: service price and duration variations by size and coat type
- #59 feat: production compose stack with worker and scheduler
- #196 feat: favicon del brand PawDesk (#193)
- #198 fix: fallback PNG della favicon per Safari e iOS (#195)
- #211 feat: creazione inline di cliente e pet dal form appuntamento (#199)
- #217 feat: creazione pet dal contesto cliente con proprietario precompilato e redirect consapevoli (#214)
- #222 feat: bottone "Nuovo appuntamento" nel calendario con slot corrente precompilato (#220)
- #226 feat: email cliente facoltativa con guardie sul canale di comunicazione (#223)
- #229 feat: telefono cliente con normalizzazione e selettore del prefisso progressivo (#227)
- #235 feat: servizio di booking condiviso e azione "Prenota" dal contesto cliente (#232)
- #242 feat: wizard "prima visita" con cliente, animale e prenotazione in una schermata (#240)
- #250 feat: copy preventiva sui campi e titoli composti nei trattamenti (#249)
- #252 feat: micro-fix di coerenza nel pannello (#251)
- #262 feat: selettore anno e export CSV nella pagina Fatturato (#259)
- #264 feat: elenco appuntamenti tabellare con link dal calendario (#261)
- #266 feat: coda Richieste dal calendario, toolbar ripensata e poll automatico (#265)
- #268 feat: coda Richieste nel menu di navigazione con badge nativo (#267)
- #280 feat: campo Razza nello step Pet del wizard e nelle creazioni inline (#276)
- #285 chore: aggrega i bump di dicembre di composer, npm e gh-actions (#284)
- #32 Add database migrations, models, factories, and tests for core entities
- #35 Add CI pipeline with GitHub Actions
- #36 Add production-ready Dockerfile for Dokploy deployment
- #47 feat: Queue infrastructure
- #48 feat: Notification events & infrastructure
- #63 feat: add ruvido (wire) coat type
- #70 feat: dashboard Fatturato e tasse (regime forfettario)
- #96 feat: verify email changes via magic link (#71)
- #104 feat: chart a larghezza piena, gruppo Gestione e filtri trattamenti (#98, #99, #100)
- #108 feat: encrypted nightly SQLite snapshots with restore verification
- #154 feat: cancel link per il cambio email + notifica post-conferma
- #155 feat: membership del tenant richiesta in ogni check di policy (#92)
- #156 feat: MFA TOTP opt-in con challenge nel flusso magic link (#76)
- #162 feat: hardening cookie di sessione in produzione (#157)
- #172 feat: tetto assoluto di sessione 72h con MFA e 12h senza, idle 24h (#158)
- #176 feat: step-up TOTP sul cambio email e revoca delle sessioni
- #177 feat: rinnovo del cap assoluto via step-up TOTP in quarantena
- #180 feat: step-up TOTP e notifica su creazione, promozione e revoca Admin (#160)
- #181 feat: igiene sessioni self-service e API key mascherate (#161)

### 🐞 Bug Fixes

- #57 build: fix Filament theme build by providing vendor to node stage
- #61 fix: production deployment fixes (autorun, sqlite volume, cache migration)
- #67 fix: populate pets table species/size/coat filters
- #68 fix: populate customers table preferred channel filter
- #69 fix: scope appointment lookups explicitly to the current tenant
- #88 fix: enforce appointment status transitions (#78)
- #89 fix: tenant-aware user deletion — detach instead of hard delete (#79)
- #94 fix: trust forwarded proxies and rate-limit magic links per email (#72)
- #101 fix: allineare l'informativa privacy alla rimozione del consenso marketing (#90)
- #107 fix: force production env vars in the compose stack
- #131 fix: bump filament 5.12 with tenant-scope pin rewritten for async filter options (#120)
- #144 fix: make tenant factory slug unique to kill flaky collision (#143)
- #147 fix: declare least-privilege token permissions in ci workflow (#130)
- #151 fix: atomic appointment creation and totals refresh on completed create
- #163 fix: nasconde il setting buffer_minutes non ancora implementato (#81)
- #179 fix: grafico fatturato 21:9 su schermi grandi e bottone Cambia email dentro il campo
- #188 fix: maxLength(1) su tutte le cifre del challenge di login
- #191 fix: cifre OTP completamente visibili nelle schermate di verifica
- #248 fix: delete guard sui servizi con storico appuntamenti (#244)
- #258 fix: rimozione dell'import non composto che bloccava pest --parallel (#245)
- #283 fix: sblocca la CI aggiornando commonmark e ignorando l'advisory openspout (#281)
- #288 fix: installa estensione gd nell'immagine docker (#218)

### 🔒 Security

- #291 fix: sblocca la CI bumpando carbon e commonmark (#289)
- #295 fix: rimuove l'ignore stale dell'advisory openspout (#282)
- #296 fix: bumpa email-validator, php-generator e nette/utils (#294)
- #298 test: copre il respingimento del proprietario extra-tenant nei form pet (#215)
- #300 fix: rende esplicita la deleteAny dei servizi e il controllo per record del bulk (#247)
- #302 fix: bumpa livewire, php-generator e openspout per gli advisory del feed (#301)
- #304 fix: passa la FK service_id del pivot da cascade a restrict (#246)

### ⬆️ Dependencies

- #117 build(deps-dev): bump laravel/pint from 1.32.1 to 1.32.3
- #121 build(deps-dev): bump prettier from 3.9.10 to 3.10.1
- #122 build(deps-dev): bump nunomaduro/collision from 8.9.5 to 8.9.6
- #124 build(deps-dev): bump larastan/larastan from 3.14.0 to 3.15.0
- #125 build(deps-dev): bump vite from 8.3.6 to 8.3.8
- #126 build(deps): bump laravel/vonage-notification-channel from 3.3.5 to 3.5.0
- #190 build(deps-dev): bump minimatch from 11.0.9 to 11.0.10
- #297 build(deps): bump minimatch from 11.0.10 to 11.0.31

### 🧱 Infrastructure, Testing & Docs

- #186 docs: rischio accettato sul sendAccessLink verso Admin
- #194 docs: aggiunta skill dev-workflow per il processo di sviluppo (#192)
- #30 Bootstrap Laravel 13 + Filament 5 project
- #31 Multi-tenancy & Filament panel setup
- #33 Authentication & User Management
- #34 Seeders & Initial Data
- #60 chore: update dependencies and unpin filament minor version
- #91 refactor: remove unreachable marketing consent feature (#77)
- #93 test: lock tenant isolation across policies and resource surfaces (#82)
- #97 ci: add weekly composer audit workflow (#86)
- #103 chore: bump npm dev toolchain to fix minimatch globparts DoS (#102)
- #106 chore: pin composer platform to PHP 8.5 (#87)
- #109 chore: bump symfony components for 10 security advisories
- #113 chore: pin Docker base images to digests and enable Dependabot (#74)
- #129 chore: pin external GitHub Actions to full commit SHAs (#111)
- #132 chore: combined stylelint 18 + config-standard 41 bump, group npm dev deps (#123, #128)
- #141 chore: bump pinned actions to current majors and group github-actions updates (#133, #134, #136, #138)
- #142 chore: bump tinker and mailgun-mailer, group composer minor/patch, ignore typescript 7 (#137, #139)
- #146 ci: build the production docker image on every push and PR (#112)
- #149 chore: bump pest to ^5 with phpunit 13
- #150 test: coverage in CI, PHPStan su tests/ e factory coerenti
- #153 test: pin that backfilled appointments never notify (resolution for #152)
- #164 test: asserisce contenuto email e SMS delle notifiche appuntamento (#84)
- #165 chore: pulizia codice, helper Money, WhatsApp fallback e hardening registrazioni (#85)
- #166 chore: aggiorna runtime, Docker e CI a PHP 8.6 (#87)
- #175 chore: rimozione stack TypeScript e conversione vite.config in .mjs
- #187 perf: notifiche di detection auth in coda
- #189 refactor: sezioni Profilo estratte in schema builder
