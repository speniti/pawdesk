# Design — MFA TOTP (issue #76)

Data: 2026-11-28 · Stato: approvato dal titolare (conferma governance A+B e revisione post-secondo-parere)
Processo: brainstorming + review security-engineer (SOLIDA CON RISERVE) + secondo parere laravel-specialist (SOLIDA CON CAVEAT) convergenti.

## 1. Obiettivo e minaccia

Finding M4 (security review): l'accesso è single-factor via magic link (token 64 char, sha256 in cache, single-use, TTL 15 min — robusto in sé ma unico fattore). La compromissione di una casella email Admin dà accesso completo ai dati clienti del tenant.

Strategia a due fasi confermata dal titolare:

- **Fase 1 (questa PR)**: TOTP opt-in per tutti gli utenti del pannello. Retrocompatibile al 100% — nessun utente esistente cambia comportamento.
- **Fase 2 (PR separata, solo progettata qui)**: TOTP obbligatoria per ruolo Admin via enforcement nativo Filament, senza lockout (redirect all'iscrizione, non blocco).

Residuo accettato della fase 1: la mailbox di un Admin senza MFA resta fattore unico (M4 aperto per quell'utente) finché non si iscrive — il banner di governance e la metrica di coverage esistono proprio per governare questa finestra.

## 2. Decisioni chiave

| Decisione | Esito | Fonte |
|---|---|---|
| Provider TOTP | `PawDeskAppAuthentication extends AppAuthentication` (sottoclasse del provider, NON delle action vendor) | laravel-specialist (pattern documentato docs 5.x); verificato in vendor: `getActions()` pubblico + late static binding |
| Recovery codes | `->recoverable()` dalla fase 1 (default vendor spento) | security-engineer [required] |
| Challenge | Inline in `MagicLinkConfirmation`, token magic link NON consumato prima della verifica | security-engineer [required] |
| Seconda prova per Disable/Regenerate | Codice TOTP corrente (contromisura session-hijack) | security-engineer |
| Reset device perso | Verifica umana fuori dalla mailbox + comando artisan | security-engineer [required]; confermato dal titolare (B) |
| Governance fase 1 | Banner dashboard Admin senza MFA + log warning + metrica coverage | confermato dal titolare (A) |
| Constraint composer | `filament/filament` `^5.7.0` → `^5.12.0` (lock già a v5.12.0; API canoniche `*FormComponents`) | laravel-specialist M1 |
| Rate limiting challenge | Metodi limiter del vendor + invalidazione stato al limite (throughput attenuato dal magic-link limiter) | convergenza |
| Reiuso codice | `shouldPreventCodeReuse: true` sempre (regola fissa) | entrambi [required] |
| APP_KEY | Compromessa = segreti leggibili: accettato nel threat model, con caveats operativi (§5) | security-engineer [recommended] |

## 3. Fase 1 — design

### 3.1 Storage e modello

- Migration: due colonne nullable `text` su `users`: `app_authentication_secret`, `app_authentication_recovery_codes`. Ciphertext array di 8 codici ≈ centinaia di byte (TEXT sufficiente). Nessun default, nessun indice. `down()` = `dropColumn`.
- `App\Models\User`: implementa `Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication` e `HasAppAuthenticationRecovery`, con i trait vendor `InteractsWithAppAuthentication(Recovery)` (forniscono cast `encrypted` / `encrypted:array`, `mergeHidden`, holder name = email). Le colonne MFA restano **non fillable** (l'attributo `#[Fillable]` esistente non cambia; i trait scrivono via attributo + `save()` esplicito) — anti mass-assignment.
- Cache store di produzione: deve essere **persistente e condiviso tra worker** (requisito documentato dal vendor per le chiavi anti-reuse `forever`; prod già su `CACHE_STORE=database`).

### 3.2 Provider custom

`app/Filament/Auth/MultiFactor/PawDeskAppAuthentication.php`:

```php
final class PawDeskAppAuthentication extends AppAuthentication
{
    public static function make(): static // firma vendor, risolto via container
    /** Override dell'unico punto di estensione pubblico verificato: getActions() */
    public function getActions(): array // 3 action app-space (§3.3)
}
```

- `getActions()` è pubblico in vendor e chiamato via `$this->getActions()` da `getManagementSchemaComponents()` → late static binding: tutta la UI vendor (profilo, pagina setup-required) raccoglie automaticamente le nostre action.
- Istanza registrata sul pannello: `->multiFactorAuthentication(PawDeskAppAuthentication::make()->recoverable()->brandName('PawDesk'), isRequired: false)`. Il vendor la memorizza e la riusa ovunque (challenge, profilo, enforcement).
- Header PHPDoc: nota di versione ("verificato contro Filament 5.10–5.12; override di getActions() = punto di estensione per la UX senza password") — touchpoint centralizzato per le upgrade (§Appendix).

### 3.3 Action in app-space senza password

Le action vendor (`SetUp/Disable/RegenerateAppAuthenticationAction`) sono **factory statiche** `make(AppAuthentication): Action` con closure di rate-limit saldate al campo `password` (`currentPassword()` — impossibile in app senza password: SetUp lancia `LogicException` se il campo manca; Disable/Regenerate fanno `validateOnly` sul suo state path). Impossibili da estendere e da svuotare del campo: si costruiscono in app-space con soli componenti e metodi pubblici vendor.

`app/Filament/Auth/MultiFactor/Actions/` (etichette in italiano, coerenti col resto dell'app):

1. **SetUp**: wizard 2 step — (a) QR da `PawDeskAppAuthentication::generateQrCodeDataUri()` (metodo pubblico; usa `chillerlan/php-qrcode`, già transitiva — NON aggiungere `bacon/bacon-qr-code`) + secret mostrato per inserimento manuale; (b) conferma con `OneTimeCodeInput` validato via `verifyCode($code, $provider->getSecret($user), shouldPreventCodeReuse: true)` → `saveSecret($user, $secret)`. Se `recoverable()`: generazione + presentazione recovery codes con conferma di lettura.
2. **Disable**: richiede il **codice TOTP corrente** (o recovery code) come seconda prova → `saveSecret($user, null)` + azzeramento recovery codes. Contromisura session-hijack: nella minaccia "sessione rubata" la mailbox è già compromessa, quindi il fattore 1 non è una prova valida.
3. **RegenerateRecoveryCodes**: stessa seconda prova, poi `saveRecoveryCodes($user, generati)` con presentazione nuova.

Rate limit delle action (tentativi codice nei modali): il vendor lo fa dentro i closure delle sue factory; le nostre action usano lo stesso schema (DanHarrin livewire rate limiting, 5 tentativi) replicato in app-space.

### 3.4 Challenge nel flusso magic-link

`app/Filament/Pages/Auth/MagicLinkConfirmation.php` — ordine verificato:

1. **mount** invariato (`isValid` non consumante, già presente). Il token resta in proprietà pubblica: è già nell'URL (mount string $token), nasconderlo in Livewire non aggiunge nulla.
2. **confirm()** (pulsante "Conferma l'accesso"):
   - `$user = MagicLinkService::resolve($token)` — NUOVO metodo lookup non consumante (`Cache::get` + `User::find`; `consume()` resta per il pull). Se null: messaggi identici a oggi (enumeration-neutral).
   - `$provider = MultiFactorChallenge::make()->getFirstEnabledProvider($user)` — **null** → path attuale completo (login → `session()->regenerate()` → `LoginResponse`): zero cambi per chi non ha MFA.
   - **non-null** → salva identità cifrata in proprietà Livewire `#[Locked]` (pattern `userUndertakingMultiFactorAuthentication` del vendor, copiato in casa: `encrypt(['userKey' => Filament::getUserScopedAuthIdentifier($user), 'token' => $token])`, confronto `hash_equals` al submit) e renderizza `MultiFactorChallenge::make()->getFormComponents($user)` (API canonica post-5.12; il picker provider è inerte con un provider solo). **Nessuna autenticazione, nessun consumo del token.**
3. **submitChallenge()**:
   - risolve identità dalla `#[Locked]`, ricarica `$user` da DB;
   - `$provider->isRateLimited($user)` → **invalida lo stato challenge** + `Log::warning` (pattern trip-wire esistente) + redirect al login: serve un magic link nuovo;
   - validazione del form: le rule dei componenti vendor verificano con secret/utente espliciti e `shouldPreventCodeReuse: true`; recovery code via `verifyRecoveryCode($code, $user)` (lock pessimistico + transazione vendor);
   - fallito → `$provider->hitRateLimiter($user)`, resta in challenge con messaggio neutro; subito dopo, se `isRateLimited($user)` è diventato true → come sopra (invalidazione + log);
   - valido → `Cache::lock` attorno al **consume** (`Cache::pull`): token presente → pull, `email_verified_at` se null, `Filament::auth()->login($user)`, `session()->regenerate()` (dopo il login, com'è oggi), pulizia stato challenge, redirect `LoginResponse`.
   - token assentito (scaduto/consumato da altro tab) → messaggio neutro + redirect login.

Il `Cache::lock` chiude la race del double-consume (store database non-atomico sul pull; blast radius odierno = "link cliccato due volte").

Throughput attacker: 5 tentativi per round poi serve magic link nuovo → limitato dal limiter per-inbox (5/ora) ≈ 25 tentativi/ora ≈ <1%/giorno (probabilità per tentativo ≈ 1.7e-5, finestra ±4 min).

### 3.5 MagicLinkService

- Nuovo `resolve(string $token): ?User` — `Cache::get` non consumante + `User::find`.
- `consume()` guadagna `Cache::lock` attorno al pull (semantica invariata per i chiamanti).
- `TTL_MINUTES = 15` invariato; chiavi cache invariate.

### 3.6 Comando `pawdesk:mfa-reset`

`app/Console/Commands/MfaReset.php` — `pawdesk:mfa-reset {user : ID o email}`:

- Precondizione di processo (fuori dal comando): verifica umana su canale che la mailbox NON controlla (video call con il titolare / contatto telefonico noto). Un reset verificato solo sulla mailbox è autodistruttivo: il TOTP protegge esattamente il caso "mailbox compromessa".
- Il comando: conferma interattiva (skip con `--force`), azzera `app_authentication_secret` + `app_authentication_recovery_codes`, audit log (`Log::info` con operatore e motivo opzionale `--reason=`), notifica alle mailbox note dell'account (email corrente + pending email se presente).

### 3.7 Governance fase 1

- **Banner** non bloccante nella dashboard: widget `MfaEnrollmentBanner` negli header widgets di `App\Filament\Pages\Dashboard`, visibile solo a `UserRole::Admin` con `app_authentication_secret` blank, callout con link a `/profile`.
- **Log** `Log::warning` su challenge esaurite (§3.4) — segnale di attacco/attrito.
- **Metrica di coverage** (query documentata, nessuna UI): `User::role(Admin)->whereNotNull('app_authentication_secret')->count()` vs totale Admin.
- **Criterio di attivazione fase 2**: decisione del titolare nel PR fase 2; raccomandazione: data fissa comunicata in anticipo — la Closure nativa la supporta (`now()->greaterThan(config('mfa.required_from'))`).

### 3.8 Constraint composer

`composer.json`: `"filament/filament": "^5.12.0"`. Il lock è già v5.12.0 (zero cambi installazione): elimina la classe di rotture da lock parziale/reverted — `MultiFactorChallenge` esiste solo da v5.8.0, `Filament::getUserScopedAuthIdentifier()` solo da v5.10.0.

## 4. Fase 2 — progettata, non implementata (PR separata)

```php
->multiFactorAuthentication(
    PawDeskAppAuthentication::make()->recoverable()->brandName('PawDesk'),
    isRequired: fn (): bool => Filament::auth()->user()?->role === UserRole::Admin,
)
```

- `isRequired` è `bool | Closure` valutato per-request via `evaluate()`: solo gli Admin scatenano l'enforcement; il `?->` tollera le request non autenticate.
- Enforcement nativo: `EnsureMultiFactorAuthenticationIsEnabled` → `redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl())` — **redirect, non lockout**: intended URL preservato in sessione, wizard di setup inline (con recovery codes perché `recoverable()`), "Continua" riprende il lavoro. Nessun loop: la pagina setup-required non porta il suo stesso middleware ed è fuori dal tenant middleware (il primo Admin senza tenant può completare l'iscrizione).
- Admin che disabilita l'MFA dopo l'iscrizione → ri-reindirizzato al setup: coerente, nessun buco.
- Se un giorno si aggiunge il provider Email: l'enforcement nativo è "almeno un secondo fattore", non "TOTP" — irrilevante ora, da ricordare.
- Impatto test noto: all'attivazione i test login con Admin senza MFA si rompono (redirect) → PR separata con fixture `withMfa()` nelle factory admin e rollout in data concordata.

## 5. Sicurezza — semantica e regole fisse

1. **Nessuna verifica TOTP senza `shouldPreventCodeReuse: true`** (default vendor è false; le rule dei componenti vendor lo forzano già). **Eccezione — conferma durante il setup**: il wizard di Filament rivalida tutti i passi al submit dopo aver già validato il passo QR al passaggio "avanti", quindi la stessa verifica gira due volte e l'anti-replay rifiuterebbe il timestep appena consumato; durante il setup non esiste ancora nessun secret salvato da proteggere (il codice è solo prova di possesso pre-salvataggio), quindi la rule del SetUp verifica senza flag, fedele al vendor. Il replay-protection resta obbligatorio dove il secret è attivo: challenge, disattivazione, rigenerazione (form singoli a validazione unica).
2. **Secret sempre esplicito** nelle chiamate a `verifyCode`: pre-login `Filament::auth()->user()` è null e il fallback del vendor risolverebbe l'utente sbagliato.
3. Non autenticare mai prima della challenge (nessuna partial session); `session()->regenerate()` resta dopo il login.
4. Messaggi di errore identici per token invalido/scaduto e challenge neutra prima del codice valido (enumeration-neutral).
5. Recovery code intercettato via phishing = TOTP equivalente: minaccia phishing standard, mitigata dal richiedere magic link fresco (fattore 1).
6. APP_KEY compromessa = segreti TOTP decifrabili (AES-256-GCM): accettato (chi ha APP_KEY+DB controlla già sessioni). Caveats operativi: procedura di rotation APP_KEY con re-cifratura colonne documentata; backup cifrati con chiave separata dalla APP_KEY (BACKUP_SNAPSHOT_KEY resta escrow fuori host in password manager del titolare); APP_KEY mai nei dotfile committati.
7. Le colonne MFA mai in `#[Fillable]`, mai in API response (trait già `hidden`).

## 6. Testing

Factory: stato `withMfa()` (secret via `generateSecret()` del provider, recovery codes generati e hashati conforme a `saveRecoveryCodes`).

Battery nuova (`tests/Feature/Auth/`):

1. Setup via profilo end-to-end: mount azione → conferma codice → `app_authentication_secret` cifrato a DB → banner Admin sparito.
2. Challenge pre-login end-to-end: magic link → TOTP valido → login + `session()->regenerate()` → accesso pannello. **Il magic link NON è consumato prima della verifica TOTP** (token ancora presente dopo challenge fallita).
3. Riuso dello stesso codice bloccato (anti-replay).
4. Recovery code: accettato alla challenge e bruciato; secondo uso rifiutato; recovery code anche su Disable/Regenerate.
5. Disable + Regenerate **senza password** (le nostre action) e con codice TOTP corrente richiesto.
6. 5 tentativi falliti → limiter vendor tripped → **stato challenge invalidato** (serve magic link nuovo) + `Log::warning` scritto.
7. Race double-consume: due confirm concorrenti → una sola sessione.
8. `pawdesk:mfa-reset`: azzera colonne, audit log, notifica inviata.
9. Corda di sicurezza provider: `Filament::getMultiFactorAuthenticationProviders()[0] instanceof PawDeskAppAuthentication`.
10. Snapshot anti-regressione passwordless: nessun campo `password` negli schemi dei modali MFA (un `currentPassword` riapparso dopo un update vendor farebbe fallire ogni submit — i test lo fermano prima del rilascio).
11. Banner: visibile ad Admin senza secret, invisibile a Staff e ad Admin iscritto.

Test login esistenti: restano verdi (utente senza MFA → `getFirstEnabledProvider` null → path invariato). PHPStan/pint puliti. Suite parallelizzata (sqlite :memory:) invariata.

## 7. Vincoli architetturali — cosa NON fare

- NON mutare l'`Action` restituita dalle factory vendor (closure saldati al campo password → rottura a runtime nei modali, test unit ciechi).
- NON usare `app()`/container `extend()` per le action: le factory sono invocate staticamente dentro `AppAuthentication::getActions()`, nessun binding da estendere.
- NON invocare metodi/proprietà protected o `#[Unexposed]` del vendor.
- NON forkare `MultiFactorChallenge`: è l'API documentata per challenge fuori dalla login; il fork perde i fix vendor (5 in 5.x).
- NON scrivere chiavi cache vendor hardcoded (`filament:auth:...`): passare sempre dai metodi pubblici del servizio.
- NON aggiungere `bacon/bacon-qr-code`: QR solo via `generateQrCodeDataUri()`.
- NON toccare mai i nomi colonna convenzionali `app_authentication_secret`/`app_authentication_recovery_codes` (trait vendor hardcoded su quelle).

## 8. File toccati (fase 1)

| File | Azione |
|---|---|
| `composer.json` | constraint `^5.12.0` |
| `database/migrations/*_add_mfa_columns_to_users_table.php` | nuova |
| `app/Models/User.php` | contratti + trait vendor |
| `app/Filament/Auth/MultiFactor/PawDeskAppAuthentication.php` | nuova |
| `app/Filament/Auth/MultiFactor/Actions/{SetUp,Disable,RegenerateRecoveryCodes}Action.php` | nuove |
| `app/Providers/Filament/PawDeskProvider.php` | registrazione provider |
| `app/Filament/Pages/Auth/MagicLinkConfirmation.php` | challenge |
| `app/Services/MagicLinkService.php` | `resolve()` + lock |
| `app/Console/Commands/MfaReset.php` | nuova |
| `app/Filament/Widgets/MfaEnrollmentBanner.php` | nuova (banner dashboard) |
| `database/factories/UserFactory.php` | stato `withMfa()` |
| `tests/Feature/Auth/*` | battery §6 |

## Appendix A — Checklist upgrade Filament

**Ogni minor 5.x**
1. Release notes filtrate per `multi-factor|MultiFactor|challenge|auth|AppAuthentication|EditProfile`.
2. `composer update filament/filament` in branch; la test battery §6 è il canarino — LOUD in CI, mai silent in produzione.
3. `grep -rn "@deprecated" vendor/filament/filament/src/Auth/MultiFactor/`: sostituire preventivamente i metodi deprecati che usiamo (oggi: varianti `*SchemaComponents` → `*FormComponents`).
4. Confronto visivo dei 3 modali MFA (nuovi step vendor da replicare in app-space?).
5. **Profile::content() override** (da iterazione UI 02/12/2026): il metodo vendor è `#[Unexposed]` e costruisce la sezione MFA senza descrizione; il nostro replicà anche `getMultiFactorAuthenticationContentComponent()` (ordinamento provider, Group statePath). Confrontare i corpi vendor a ogni upgrade: label trans key, `compact/divided/secondary`, ordinamento. Gli handler Alpine del campo OTP segmentato usano SOLO apici singoli (gli attributi extra Filament non vengono escapati).

**Ogni major (v6)**
1. Script ufficiale di upgrade, poi rilettura dei 4 file app-space (`PawDeskAppAuthentication`, 3 action, `MagicLinkConfirmation`).
2. Ordine di probabilità di movimento: `MultiFactorChallenge` (la più giovane, v5.8) → componenti form (`OneTimeCodeInput`, `Wizard`) → `EditProfile::content()` → contratti utente (storicamente fermi).
3. Diff del contract `MultiFactorAuthenticationProvider` (5 righe).
4. Migration/colonne: non toccarle (vendor hardcoded; un cambio sarebbe evento documentato in upgrade guide).
5. Rieseguire battery §6.

**Sempre**: le API supportate sono quelle della pagina docs "Users → Multi-factor authentication" — se ciò che usiamo sparisce da lì, migrare subito: è il miglior predittore del prossimo major.
