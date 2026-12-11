# Vendite, gestionale e social (ramo `business`)

Cardoscope Business tiene i conti del negozio di carte: magazzino, acquisti
di collezioni, vendite su ogni canale, spedizioni, contestazioni. Scrive
tutto nel gestionale del negozio mentre succede e prepara i post per i social
con un controllo delle regole italiane ed europee.

Codice: `account/src/biz/` (PHP), pagine `frontend/src/pages/Biz*.tsx`,
test `account/tests/run.php`, simulazione `account/bin/simulate.php`,
processo in background `account/bin/worker.php`.

## Menù fisso dell'app

| Voce | Indirizzo | Cosa c'è |
| --- | --- | --- |
| Profilo | `/business/profilo` | ragione sociale, P.IVA (controllata), regime IVA; collegamenti a eBay, Cardmarket, Instagram, Facebook, Discord, Twitch, YouTube; collegamento al gestionale con mappatura |
| Vendite | `/business/vendite` | incasso, margine, commissioni per canale; vendita al banco; ordini eBay e file Cardmarket; accesso allo studio social |
| Inventario | `/business/inventario` | giacenze, costo, prezzo, giorni in magazzino; movimenti e storico prezzi; sessioni chiuse da caricare come acquisto |
| Ordini | `/business/ordini` | ordini per stato (da spedire, da pagare, spediti, consegnati), dettaglio, tracking, spedizione, annullo, rimborso |
| Help | `/business/help` | Segnala un problema, Apri una contestazione (12 tipi), Lista contestazioni |

Sul telefono il menù è una barra in basso; sul computer una colonna a sinistra.
Le pagine nuove sono in italiano (prima versione per negozi italiani).

## Il giro dei dati

1. Una sessione di scansione chiusa diventa un **acquisto**: il prezzo pagato
   per il lotto si divide sulle carte in proporzione al valore, al centesimo.
   Ogni carta ha così il suo costo, base del margine.
2. Ogni variazione di magazzino passa da un **registro dei movimenti**
   (acquisto, vendita, annullo, reso, rettifica, omaggio) con chiave di
   idempotenza: la stessa richiesta ripetuta muove la merce una volta sola.
3. Un **ordine** (banco, eBay, Cardmarket, sito) impegna le carte; quando è
   pagato le scarica. Le vendite già fatte su un marketplace si registrano
   anche senza giacenza e sono segnate "vendute oltre la giacenza".
4. **Spedizione**: corriere e numero; per eBay il tracking va anche a eBay.
   Gli eventi del corriere arrivano da un servizio di tracking a un indirizzo
   segreto del negozio; "consegnato" chiude l'ordine.
5. **Rimborsi** e **contestazioni** scrivono una nota di credito; un reso può
   rimettere le carte in magazzino.
6. **Report**: incasso, costo, commissioni, rimborsi e margine per canale; a
   parte la base del regime del margine (vendite nette meno costo d'acquisto)
   da passare al commercialista.

## Collegamento al gestionale

- Database: PostgreSQL o MySQL/MariaDB. Il titolare inserisce indirizzo,
  porta, database, utente e password (cifrata con libsodium, chiave
  `BUSINESS_SECRET_KEY`; non torna mai indietro).
- Cardoscope legge la struttura e **propone la mappatura** per nomi tipici
  italiani e inglesi (articoli/codice/descrizione, movimenti/causale,
  documenti/numero/totale, righe/documento_id…). Il titolare la corregge e la
  attiva. Le causali si possono rinominare (es. `carico_acquisto` → `CAR-ACQ`).
- Se il gestionale calcola la giacenza dai movimenti, Cardoscope non la
  sovrascrive (scrive solo i movimenti).
- **Tempo reale con coda**: ogni modifica entra in una coda nella stessa
  transazione; l'invio parte subito (max 1,5 s nella richiesta), il resto lo
  fa il worker. Se il database non risponde la coda aspetta, nell'ordine, con
  attese crescenti (1 min … 24 h, poi "fermo" da guardare). Ogni scrittura è
  idempotente (`rif_esterno` o numero documento).
- Sicurezza: indirizzi privati e riservati rifiutati (il server non si usa per
  raggiungere la propria rete), nomi di tabelle e colonne solo dalla
  struttura letta, valori sempre come parametri, errori senza password.
- "Confronta le giacenze" mostra le differenze tra i due lati.
- Un gestionale di esempio: `docs/business/gestionale-esempio.sql`.

## Canali: cosa si può fare davvero (verificato a dicembre 2026)

| Piattaforma | Cosa fa Cardoscope | Come |
| --- | --- | --- |
| eBay | ordini in arrivo con commissioni, tracking verso eBay, quantità aggiornate, richieste "non ricevuto", resi, contestazioni di pagamento | Fulfillment API (getOrders, createShippingFulfillment, payment_dispute_summary), Inventory API (bulk_update_price_quantity), Post-Order API; notifica obbligatoria di cancellazione account |
| Cardmarket | file dello stock da caricare, ordini importati da file | l'help di Cardmarket dice che oggi non accetta nuove richieste API e vieta di dare le credenziali API a software di terzi |
| Instagram | storie e post, metriche | Content Publishing API (media_type STORIES, solo account professionali), insights; metriche delle storie per 24 ore, nulla sotto 5 visualizzazioni, risposte dall'Europa non contate; parametro `is_ai_generated` disponibile |
| Facebook | post sulla pagina, reazioni, commenti, condivisioni | Graph API |
| Discord | messaggi nel canale | webhook (nessuna metrica) |
| Twitch | annunci in chat | Send Chat Announcement, max 500 caratteri, scope moderator:manage:announcements |
| YouTube | testo pronto da incollare | i post via API (posts.insert) sono in prova solo per partner selezionati; `YOUTUBE_POSTS_API=1` se il progetto viene ammesso |

Ogni piattaforma si può collegare **in simulazione**: stesso codice, risposte
di una piattaforma finta. Le metriche simulate crescono con le ore e non sono
previsioni.

## Studio social

Stile (Amichevole, Esperto, Energico, Istituzionale, Ironico) → obiettivo
(nuovi arrivi, offerta, carta del giorno, evento, diretta, concorso, avviso,
ringraziamento) → dettagli dai dati del negozio → bozza per piattaforma →
controllo delle regole → approvazione del titolare → pubblicazione → numeri.

- Testi: con `SOCIAL_AI_KEY` un modello (endpoint compatibile OpenAI, Mistral
  di default) scrive la bozza; se inventa un numero non presente nei dati la
  bozza viene scartata e si usa il modello fisso. Senza chiave, modelli fissi.
- Immagine della storia (1080x1920) disegnata dal server nello stile A, con
  le note legali stampate sotto.
- Report: per piattaforma, per stile, per obiettivo; tasso di interazione =
  interazioni / copertura.
- Piano suggerito (Pro): prossime due settimane dai dati (arrivi, carte ferme
  da 60 giorni, carta più preziosa, Twitch collegato, ringraziamento), con il
  motivo di ogni idea.

### Regole controllate prima di pubblicare

| Regola | Fonte | Cosa fa Cardoscope |
| --- | --- | --- |
| Annuncio di sconto con il prezzo più basso dei 30 giorni precedenti | Codice del consumo art. 17-bis (dir. 98/6/CE art. 6-bis) | calcola il prezzo dallo storico, lo scrive accanto a ogni carta, blocca se manca lo storico o se non è uno sconto |
| Concorsi a premi: comunicazione al Ministero 15 giorni prima, regolamento, cauzione, estrazione davanti a notaio o Camera di commercio | D.P.R. 430/2001, MIMIT | blocca senza riferimento della comunicazione e link al regolamento |
| Lotterie, tombole, pesche: solo enti senza scopo di lucro | D.P.R. 430/2001 artt. 13-14 | blocca |
| Nessun invito ai bambini a comprare o a chiedere ai genitori | dir. 2005/29/CE all. I n. 28; Codice del consumo art. 26 | blocca "chiedi ai genitori", segnala "compralo subito" |
| Pubblicità riconoscibile | Codice del consumo art. 22; Digital Chart IAP | aggiunge #adv ai contenuti pagati da un marchio |
| Affermazioni da dimostrare | Codice del consumo artt. 20-23 | segnala "il più economico", "numero 1" |
| Dati personali | GDPR artt. 5-6 | blocca email e telefoni nel testo |
| Contenuti generati con IA | AI Act art. 50 (dal 2 agosto 2026) | approvazione umana obbligatoria; etichetta facoltativa |
| Limiti delle piattaforme | regole delle piattaforme | accorcia, conta gli hashtag |

Non è consulenza legale: è una lista dei controlli più comuni. Fuori
dall'Italia i concorsi seguono regole nazionali (avviso).

## Help: le contestazioni

Help è anche nel menu principale dell'app (Scansiona, Cerca, Collezione, Negozio, Help), per tutti, all'indirizzo `/help`:
- chi ha l'account manda una segnalazione a Cardoscope (`POST /account/business/support`): senza negozio resta in `acct_reports` (al massimo 5 al giorno) e arriva via email a `SUPPORT_EMAIL`; per chi è in un negozio diventa un ticket del negozio (T-…);
- chi non ha l'account trova l'indirizzo info@cardoscope.app e l'accesso con il codice;
- chi è in un negozio vede anche i collegamenti ad "Apri una contestazione" e "Lista contestazioni".

12 tipi, ognuno con cosa preparare, come si risolve di solito e il nome sul
canale: non ricevuto, carta diversa dalla descrizione, condizione peggiore,
carta/edizione/lingua sbagliata, danneggiata, carte mancanti, sospetta
contraffazione, recesso (14 giorni, solo vendite a distanza), cliente che non
paga, contestazione del pagamento, annullamento, rimborso non visto.
Stati: aperta, in attesa del cliente, tocca al negozio, alla piattaforma,
risolta (rimborso totale o parziale, reso, sostituzione, niente dovuto,
annullato), chiusa. Le richieste aperte su eBay arrivano da sole.

## Piani

Free: magazzino, vendite, ordini, Help, bozze social, simulazioni.
Pro: gestionale, eBay e Cardmarket veri, pubblicazione sui social veri, piano
di comunicazione. (`bx_plan_features` in `routes.php`.)

## Prove

```
createdb cs_test && psql cs_test < db/schema.sql
createdb gestionale_demo && psql gestionale_demo < docs/business/gestionale-esempio.sql
DB_DSN='pgsql:host=localhost;dbname=cs_test' DB_USER=... DB_PASSWORD=... php account/src/migrate.php
TEST_DB_DSN='pgsql:host=localhost;dbname=cs_test' TEST_DB_USER=... TEST_DB_PASSWORD=... \
TEST_GESTIONALE='localhost:5432/gestionale_demo' php account/tests/run.php     # 23 prove
DB_DSN=... php account/bin/simulate.php --gestionale "pgsql://utente:password@localhost:5432/gestionale_demo"
```

Risultato della simulazione: `docs/business/simulazione-esempio.txt`;
storia di esempio: `docs/business/storia-esempio.png`.

## Da fare

- Chiavi delle app (eBay, Meta, Twitch, Google) e revisione delle app da
  parte delle piattaforme (Meta App Review per `instagram_content_publish`).
- Collegare un servizio di tracking (ShippyPro, Qapla' o simili) all'indirizzo
  segreto del negozio (Profilo).
- Verificare con il commercialista: regime del margine per le carte acquistate
  da privati, documenti per gli acquisti da privati, corrispettivi.
- Traduzione inglese delle pagine nuove.
- MySQL: il codice c'è (estensione `pdo_mysql`), provarlo su un gestionale MySQL vero.
