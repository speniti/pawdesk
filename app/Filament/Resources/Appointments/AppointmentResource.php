<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\Appointments\Tables\AppointmentsTable;
use App\Models\Appointment;
use App\Models\Tenant;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

class AppointmentResource extends Resource
{
    protected static bool $isScopedToTenant = true;

    protected static ?string $model = Appointment::class;

    protected static ?string $modelLabel = 'Appuntamento';

    // Voce di navigazione della coda (riconsultazione #267, 18/12/2026 —
    // evoluzione del ruling #261 "nessuna voce di navigazione"): la coda è
    // il lavoro quotidiano dello staff e vive nel menu accanto al Calendario
    // (sort 1) col badge nativo del vendor, renderizzato server-side. La
    // visibilità della voce passa da canAccess() (viewAny, #92) — la stessa
    // garanzia che aveva il bottone toolbar del calendario, rimosso da #267.
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 1;

    protected static ?string $pluralModelLabel = 'Appuntamenti';

    public static function form(Schema $schema): Schema
    {
        return AppointmentForm::configure($schema);
    }

    public static function getNavigationBadge(): ?string
    {
        // filled('0') è TRUE (helpers.php) e il blade renderizza con
        // @if (filled($badge)): a coda vuota il valore DEVE essere null,
        // mai '0' né 0 — altrimenti il badge mostra uno zero permanente.
        $count = self::requestedCount();

        return match (true) {
            $count === 0 => null,
            $count > 99 => '99+',
            default => (string) $count,
        };
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        // Gray = il colore di "Richiesto" sulla griglia: il badge eredita
        // l'identità cromatica della coda (warning collide con "In corso",
        // primary con l'accent Amber, danger è il rosso di Annullato e Non
        // presentato).
        return 'gray';
    }

    public static function getNavigationBadgeTooltip(): string|Htmlable|null
    {
        // Il tooltip porta il numero esatto anche oltre il cap "99+": il
        // cap protegge il layout della sidebar, non l'informazione.
        $count = self::requestedCount();

        return match (true) {
            $count === 0 => null,
            $count === 1 => '1 appuntamento in attesa di conferma',
            default => "{$count} appuntamenti in attesa di conferma",
        };
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        // "Richieste", non "Appuntamenti": il badge deve contare esattamente
        // ciò che la destinazione mostra (congruenza badge-contenuto,
        // riconsultazione #267). Titolo e breadcrumb della pagina conservano
        // il nome onesto della superficie via $pluralModelLabel.
        return 'Richieste';
    }

    public static function getNavigationUrl(): string
    {
        // Il deep link ?richieste=1 è il contratto "coda onesta" (#265):
        // ListAppointments::mount() lo trasforma nel filtro stato aggirando
        // la persistenza in sessione — la voce apre la coda ogni volta.
        // Attenzione alla firma del vendor: il PRIMO argomento è il nome
        // pagina, i parametri arrivano secondo (CanGenerateUrls.php:16).
        return static::getUrl('index', ['richieste' => 1]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAppointments::route('/'),
        ];
    }

    public static function table(Table $table): Table
    {
        return AppointmentsTable::configure($table);
    }

    /**
     * La STESSA definizione della coda del bottone (oggi voce di menu):
     * stato Richiesto nel tenant corrente — contatore e righe della lista
     * non possono divergere. Il tenant risolve da Filament (il metodo è
     * statico, fuori da ogni query del resource): chi non ha la membership
     * non arriva qui perché la voce non viene registrata (canAccess), quindi
     * il caso tenant assente è solo il fuori-contesto (render senza salone)
     * e conta 0 = badge nascosto.
     */
    private static function requestedCount(): int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return 0;
        }

        return Appointment::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', AppointmentStatus::Requested->value)
            ->count();
    }
}
