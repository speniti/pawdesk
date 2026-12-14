# Clienti

Anagrafica dei clienti del salone: recapiti, note, consensi privacy, animali e trattamenti collegati. Menu **Clienti**.

## Creare un cliente

Il bottone **Nuovo cliente** sta nella pagina **Clienti** e in cima al calendario: apre una finestra laterale con un wizard in tre step, pensato per registrare un cliente nuovo — animale e prima visita compresi — mentre è al telefono. Ogni step dopo il primo è facoltativo: registrare solo l'anagrafica è un esito previsto, non un work-around.

1. **Cliente** — **Nome** e **Cognome** obbligatori; **Email** facoltativa (se compilata, non può essere già usata da un altro cliente del salone); **Telefono** obbligatorio, con prefisso paese selezionabile (formato E.164, es. `+393331234567`); **Indirizzo** cerca e seleziona dalla mappa; **Note** facoltative.
2. **Animale** *(facoltativo)* — nome, specie, sesso, taglia e manto: compila questo step solo se vuoi registrare subito un animale.
3. **Prenotazione** *(facoltativa)* — scegli **servizi**, **inizio** (la fine è calcolata automaticamente) e toelettatore: senza servizi la prenotazione non avviene e restano registrati solo i dati; l'appuntamento nasce nello stato **Richiesto**.

Premi **Registra**: cliente, animale e prenotazione vengono salvati insieme — la notifica di conferma dice cosa è stato registrato, e se hai prenotato l'appuntamento compare subito sul calendario. Puoi completare indirizzo, note e dettagli dell'animale in seguito dalle rispettive pagine.

## La tabella

Colonne: nome completo, email, telefono, canale preferito. Ricerca per nome ed email; azioni **Visualizza** e **Modifica** nel menu ⋮ di ogni riga; eliminazione anche in massa dalla selezione.

Filtri disponibili:

- **Canale preferito** — email, SMS o WhatsApp;
- **Consenso marketing** — con consenso, senza consenso;
- **Senza appuntamenti** — clienti che non hanno mai preso un appuntamento.

## Vista cliente

Statistiche in alto: **Spesa totale**, **Appuntamenti** (numero) e **Pets** (numero di animali).

Sezioni:

- **Recapiti** — email, telefono, indirizzo;
- **Note**;
- **Comunicazione** — canale preferito;
- **Privacy e consensi** — se l'informativa privacy è stata inviata e se c'è consenso marketing.

Schede collegate:

- **Pets** — animali del cliente, con azione **Nuovo pet**;
- **Trattamenti** — trattamenti eseguiti, in ordine cronologico inverso.

## Altre Azioni

Dal cliente in **Modifica**, il menu **Altre Azioni** (⋮ in alto) contiene:

- **Informativa Privacy** — invia per email l'informativa privacy (GDPR) e registra la data d'invio nella sezione *Privacy e consensi*. Serve l'email del cliente e la configurazione Mailgun del salone (vedi [Impostazioni](./07-impostazioni.md)); in ambiente locale l'invio funziona anche senza configurazione. Se qualcosa manca, PawDesk avvisa senza inviare.
- **Comunicazione** — apre **Preferenze Comunicazione**: scegli il canale preferito tra **Email** e **SMS** e conferma con **Modifica**.
- **Elimina** — elimina il cliente.

