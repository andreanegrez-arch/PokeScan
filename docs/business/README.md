# Cardoscope Business — progetto (ramo `business`)

Stato: dicembre 2026. Codice pronto sul ramo `business`, non ancora in produzione.

## Due app, un solo motore
| | **Cardoscope Business** (questo ramo) | **Cardoscope** (Arcipelago, dopo) |
|---|---|---|
| Per chi | fumetterie, negozi, grandi collezionisti | ragazzi e collezionisti appassionati |
| Grafica | proposta A "moderna e fluida": blu notte, Fredoka, cornice olografica, menu in basso sul telefono | Arcipelago in pixel art: un'isola per gioco, storie e quest (vedi `docs/arcipelago/`) |
| Soldi | abbonamento Pro (App Store, Google Play, più avanti Stripe sul web) | gratis con pubblicità + premium estetico, mai loot box |
| Store | "Cardoscope Business" | "Cardoscope" |

Server, database, riconoscimento delle carte, prezzi, account e catalogo sono gli stessi: cambia la "pelle" (frontend) e le funzioni in più.

## Cosa c'è nel ramo
### Vendite, gestionale e social (account/src/biz)
Menù fisso Profilo · Vendite · Inventario · Ordini · Help; magazzino con registro movimenti; acquisti di collezioni; vendite al banco, eBay e Cardmarket; spedizioni e tracking; contestazioni; collegamento in tempo reale al gestionale del negozio; studio social con controllo delle regole. Tutto in `vendite-gestionale-social.md`.

### Multi-gioco (backend/app/games)
Un modello unico per ogni gioco (vedi `multi-gioco.md`): Pokémon (attivo), Magic e Yu-Gi-Oh! (pronti), One Piece e Dragon Ball Fusion World (descritti, fonte del catalogo da scegliere). Endpoint `GET /api/games`.

### Negozio e staff (account/src/business.php)
- Un utente crea il negozio e ne è il **titolare**; invita i **commessi** con un codice di 6 cifre via email (valido 72 ore, 5 tentativi).
- Un utente appartiene a un solo negozio. Il titolare toglie i commessi; un commesso può uscire. Eliminando l'account: il titolare cancella il negozio con tutto, il commesso esce e le carte scansionate restano al negozio.

### Sessioni di scansione
- Sessione = un lotto (acquisto, vetrina, inventario) di un gioco. Aperta da chiunque nel negozio.
- "Scansiona in serie" apre la scansione in serie con `?session=ID`: le carte riconosciute si aggiungono alla sessione con un pulsante.
- Ogni riga: carta, quantità, lingua, versione (normale, reverse, foil), condizione (scala Cardmarket), prezzo. Modificabile finché la sessione è aperta.
- Chiusa = in sola lettura; si può riaprire. Solo il titolare la elimina.
- **Prezzi di mercato per riga**: trend e minimo Cardmarket della versione della riga (reverse e foil leggono le colonne holo), presi dall'ultimo listino salvato (`cardmarket_prices` per Pokémon, `game_prices` per gli altri giochi). Un prodotto non più nel listino non ha prezzo. Il minimo è l'offerta più bassa su tutte le lingue e condizioni: è un riferimento, non il prezzo di una carta NM italiana.
- **Prezzo proposto**: il titolare sceglie trend, minimo o nessuno (`PUT /business/price-rule`, salvato in `biz_settings`, predefinito trend). Le carte nuove senza prezzo prendono quel valore; "Metti il trend/minimo dove manca il prezzo" (`POST /business/sessions/{id}/fill-prices`) completa le righe già presenti. Il prezzo resta modificabile.
- La scansione in serie mostra trend e minimo di ogni carta riconosciuta.
- Nel carico in magazzino di una collezione, una riga senza prezzo pesa con il trend del giorno.

### Esportazioni
- **CSV** completo (sempre): carta, set, numero, codice stampato, versione, lingua, condizione, quantità, prezzo, trend e minimo Cardmarket (`trend_eur`, `low_eur`), idProduct Cardmarket.
- **Cardmarket** (Pro): `idProduct, Count, Language, Condition, isFoil, isSigned, isPlayset, isAltered, Price, Comments`.
- **CardTrader** (Pro): `Quantity, Name, Expansion code, Collector number, Language, Condition, Foil, Price`.
- I due formati seguono le pagine di caricamento dei siti ma vanno **provati con un caricamento piccolo** prima di prometterli ai negozi.

### Piani (vedi `abbonamenti.md`)
| | Gratis | Pro |
|---|---|---|
| Persone | solo il titolare | fino a 5 (`BUSINESS_PRO_MEMBERS`) |
| Sessioni aperte | 1 | senza limiti |
| Righe per sessione | 300 | 5.000 |
| Esportazioni | CSV | CSV, Cardmarket, CardTrader |
| Scansioni al mese | da decidere | da decidere |

Tutti i limiti sono in un solo punto: `business_plans()` in `account/src/business.php`.

### Interfaccia (frontend, ramo business)
- Tema "proposta A" applicato a tutta l'app del ramo (fondo di `frontend/src/index.css`).
- Pagine nuove: `/business` (negozio: crea o entra, piano, sessioni, staff), `/business/session/ID` (righe modificabili, esportazioni, chiudi/riapri/elimina).
- Voce "Negozio" nel menu. Testi IT/EN in `frontend/src/businessStrings.ts`.

## Provato
- Adattatori dei giochi e importatori (Scryfall, YGOPRODeck, join Cardmarket): 23 test (`backend/tests/test_games.py`, `test_game_catalogs.py`).
- Schema del database applicato due volte su PostgreSQL 16 (idempotente); tabelle `game_prices` e colonne `game` provate con inserimenti.
- Ricerche Pokémon con il filtro `game = 'pokemon'` provate su PostgreSQL.
- Tutte le rotte `/business` provate da capo a fondo con PHP 8.3 + PostgreSQL: limiti del piano, inviti, ruoli, sessioni, righe, esportazioni, webhook, eliminazione account.
- Frontend: controllato il codice TypeScript nuovo; **la build completa va fatta sul server** (`docker compose ... up -d --build`), perché qui mancavano le dipendenze npm.

## Da fare prima del lancio
1. Build del frontend e prova a schermo (telefono e PC) di tutto il percorso.
2. Privacy e termini per Business: dati del negozio, email dello staff, abbonamenti, nuovi fornitori (RevenueCat, Apple, Google, Stripe).
3. Partita IVA (serve per vendere abbonamenti) e prezzi del Pro.
4. Limite di scansioni del piano Gratis (Andrea).
5. Prova dei formati Cardmarket e CardTrader con un caricamento reale.
6. App negli store con Capacitor + RevenueCat (vedi `abbonamenti.md`).
7. Attivare il secondo gioco (vedi `multi-gioco.md`).
