# Calendario e appuntamenti

La dashboard di PawDesk è il calendario del salone (menu **Calendario**): qui si spostano e chiudono gli appuntamenti e si pianifica la giornata. Gli appuntamenti sono consultabili anche nell'**elenco tabellare**: la voce **Richieste** del menu — con un badge che conta le richieste in attesa di conferma — apre la coda da smaltire, e togliendo il filtro stato vedi tutto lo storico. Le prenotazioni si possono però fare anche dal contesto cliente, dal contesto animale e dal wizard "Nuovo cliente": il form è sempre lo stesso.

## La vista

- All'apertura si vede la **settimana**; dai selettori in alto puoi passare alla vista **giorno** o **mese**.
- Naviga con **precedente**, **successivo** e **oggi**; gli eventi si ricaricano automaticamente (circa ogni 30 secondi) e a ogni cambio di vista o periodo — le prenotazioni fatte da colleghi in altre postazioni compaiono da sole.
- Le fasce di apertura del salone (configurate in [Impostazioni](./07-impostazioni.md)) sono evidenziate; il resto della griglia resta in ombra. I giorni senza orari sono giorni di chiusura.
- La griglia segue la **durata dello slot** del salone (predefinita 30 minuti).
- Ogni appuntamento è etichettato «nome animale - nome cliente» e colorato secondo lo stato:

| Stato | Colore |
|---|---|
| Richiesto | grigio |
| Confermato | azzurro |
| In corso | giallo |
| Completato | verde |
| Annullato | rosso |
| Non presentato | rosso |

## Creare un appuntamento

Tre punti di partenza per prenotare, più il wizard per un cliente nuovo:

- **Dal calendario** — clicca su uno slot libero: **Inizio** e **Fine** arrivano già impostati sullo slot;
- **Dalla scheda del cliente** — bottone **Prenota**: il cliente è già selezionato, scegli solo l'animale;
- **Dalla scheda dell'animale** — bottone **Prenota**: cliente e animale sono già selezionati e bloccati, e l'elenco dei servizi è già filtrato per il suo tipo di pelo;
- **Dal wizard "Nuovo cliente"** — per un cliente alla prima visita: il bottone **Nuovo cliente** sta nel toolbar del calendario, accanto ai controlli di navigazione, e apre una finestra laterale dove registri cliente, animale e prenotazione insieme; ogni step dopo il primo è facoltativo, e se prenoti l'appuntamento compare subito sulla griglia.

Dal pannello in poi il form è identico:

1. Sezione **Cliente e Animale**:
   - **Cliente** — obbligatorio, cerca per nome o cognome (già impostato nelle prenotazioni da scheda cliente o animale);
   - **Animale** — obbligatorio; l'elenco mostra solo gli animali del cliente selezionato (già impostato nelle prenotazioni da scheda animale);
   - **Toelettatore** — opzionale, uno degli operatori del salone.
2. Sezione **Data e Ora**: imposta **Inizio**. **Fine** è calcolata automaticamente e non è modificabile: è la somma delle durate effettive dei servizi selezionati, che possono variare per taglia e tipo di pelo dell'animale.
3. Sezione **Dettagli**:
   - **Servizi** — solo i servizi attivi del catalogo; se l'animale ha un tipo di pelo, compaiono solo i servizi compatibili con quel manto. Per ogni servizio il **Riepilogo Costi** mostra in tempo reale prezzo e durata effettivi in base alla combinazione taglia + tipo di pelo dell'animale, più il totale e la durata complessiva;
   - **Note interne** — fino a 1000 caratteri, visibili solo allo staff.

   L'appuntamento nasce nello stato **Richiesto**: lo stato non si sceglie in creazione, cambia poi dal calendario.
4. Premi **Crea** (dal calendario), **Prenota** (dalle schede cliente e animale) oppure **Registra** (nel wizard "Nuovo cliente").

## Visualizzare e modificare

- Clicca su un appuntamento: si apre il pannello di visualizzazione con tutti i dettagli.
- Da lì puoi aprire **Modifica**; in modifica, nel footer, trovi anche **Elimina** (a destra).
- Trascina un appuntamento per spostarlo, oppure trascina il bordo per cambiarne la durata: gli orari si aggiornano automaticamente.

## Stati e transizioni

Il ciclo di vita previsto è:

**Richiesto → Confermato → In corso → Completato**

Transizioni ammesse:

- **Richiesto** → Confermato, Annullato
- **Confermato** → In corso, Annullato, Non presentato
- **In corso** → Completato, Annullato, Non presentato

**Completato**, **Annullato** e **Non presentato** sono stati terminali: da qui l'appuntamento non può più cambiare stato e non si può spostare o ridimensionare trascinandolo.

Per cambiare stato:

1. Apri l'appuntamento (visualizzazione o modifica).
2. Nel footer trovi un pulsante per ogni stato raggiungibile (es. **Confermato**).
3. Conferma l'avviso (*Sei sicuro di voler cambiare lo stato dell'appuntamento in …?*).

Al passaggio in **Completato** PawDesk genera automaticamente il [trattamento](./06-trattamenti.md) con durata e prezzo precompilati.

## Notifiche al cliente

Le notifiche sono automatiche, non vanno inviate a mano:

- al passaggio in **Confermato**, **Annullato** o **Completato**;
- promemoria 24 ore e 1 ora prima dell'inizio, per gli appuntamenti confermati.

Il canale dipende dalle preferenze del cliente (vedi [Clienti](./03-clienti.md)): email, oppure SMS se il cliente preferisce gli SMS e il salone ha configurato Vonage in [Impostazioni](./07-impostazioni.md).
