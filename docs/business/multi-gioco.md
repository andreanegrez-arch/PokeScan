# Scheletro multi-gioco

Ogni gioco è un modulo in `backend/app/games/` che descrive un oggetto `Game` (vedi `base.py`):

| Campo | Cosa dice |
|---|---|
| `id`, `name` | nome interno (salvato nel database) e nome mostrato |
| `status` | `live` (nell'app), `ready` (scritto e provato su dati d'esempio, da attivare), `planned` (descritto, manca o non è verificata una fonte) |
| `cardmarket_game_id`, `cardmarket_id_verified` | id del gioco nei file pubblici di Cardmarket; i file per gioco: `price_guide_<id>.json` e `products_singles_<id>.json` |
| `catalog_source`, `catalog_url` | da dove vengono set, carte, nomi, immagini |
| `code_example`, `code_location`, `parse_code` | il codice stampato sulla carta, dove si trova e come si legge |
| `languages` | lingue dei nomi nel catalogo |
| `card_id()` | gli id delle carte degli altri giochi hanno il prefisso (`magic:dmu-123`), così non si scontrano mai con Pokémon |

`GET /api/games` li elenca; `guess_game()` prova a capire il gioco dal solo codice (`OP01-001` → One Piece).

## Stato dei giochi
| Gioco | Stato | Catalogo | Prezzi Cardmarket | Codice stampato |
|---|---|---|---|---|
| Pokémon | live | TCGdex | id 6 ✅ | `SVI 025/198`, in basso a sinistra |
| Magic: The Gathering | live (18/12/2026: ricerca, pagina carta, prezzi e storico, sessioni Business con aggiunta da ricerca; annunci CardTrader dei negozi (collegamento del lunedì, gioco 1, `mtg_language` e `mtg_foil`); scansione dal codice in basso a sinistra o dal nome, `POST /scan?game=magic`, senza stima delle condizioni) | Scryfall (bulk data JSON Lines, con `cardmarket_id`; esclusi i solo digitali) | id 1 ✅ | `0123/280 R` + `DMU • EN`, in basso a sinistra |
| Yu-Gi-Oh! | ready | YGOPRODeck API v7 (anche nomi italiani) | id 3 ✅ (idProduct unito per nome: solo nomi unici) | `LOB-EN001`, sotto l'illustrazione |
| One Piece | planned | da scegliere | id 18 da verificare | `OP01-001`, in basso a destra |
| Dragon Ball Super Fusion World | planned | da scegliere | id da trovare | `FB01-001`, in basso a destra |

## Database (in `db/schema.sql`, si può rileggere senza perdere dati)
- `sets.game`, `cards.game` (default `pokemon`), `cards.printed_code` (codice a parola unica, per la ricerca diretta).
- `game_prices` + `game_price_runs`: prezzi degli altri giochi, separati per gioco. Separati perché il lavoro dei prezzi segna come "non più in vendita" i prodotti che mancano dal file del giorno: mescolando i giochi, il file di Magic cancellerebbe Pokémon.
- Le ricerche Pokémon dell'app attuale filtrano `game = 'pokemon'`: importare un altro gioco non cambia nulla per l'app di oggi.

## Lavori (backend/jobs)
- `python -m jobs.import_game_catalog --game magic [--italian] [--dry-run]`
- `python -m jobs.import_game_catalog --game yugioh [--dry-run]`
- `python -m jobs.snapshot_game_prices --game magic [--dry-run]` (rifiuta i giochi con id Cardmarket non verificato)

## Attivare un gioco "ready" (es. Magic): checklist
1. `--dry-run` di catalogo e prezzi: controllare numeri e campioni.
2. Import vero del catalogo; prezzi una volta, poi nel cron come Pokémon (stessi orari).
3. API: `/cards/search?game=` (solo giochi `live`), `/cards/{id}` e `/cards/{id}/prices` leggono da soli il gioco della carta e i prezzi da `game_prices` (fatto il 18/12/2026).
4. Scansione: leggere il codice nella zona `code_location` del gioco e cercarlo con `parse_code`; per Magic senza numero (carte prima del 2015) servono le impronte delle illustrazioni, come per i vecchi set Pokémon.
5. Immagini: Scryfall chiede credito e immagini non modificate; YGOPRODeck chiede di scaricarle sul nostro server (mai collegate dal loro).
6. Interfaccia: il gioco diventa selezionabile nelle sessioni Business (oggi i non-live sono "in arrivo").
7. Termini delle fonti riletti e citati nella privacy e nei crediti.
8. Cardmarket: il consenso scritto del 04/12/2026 riguarda i listini pubblici; dirglielo quando si aggiungono altri giochi.

## Aggiungere un gioco nuovo
1. `backend/app/games/<gioco>.py` con il suo `GAME` (codice e regex in `parse_code`).
2. Aggiungerlo a `GAMES` in `__init__.py` e a `BIZ_GAMES` in `account/src/business.php`.
3. Importatore in `backend/jobs/catalogs/<fonte>.py` che restituisce un `common.Catalog`, più i test su un campione.
4. Seguire la checklist qui sopra.

## Pacchetto da consegnare
Il ramo `business` è il pacchetto: tutto il codice sta nel repository e si mette in funzione con `git checkout business`, `git pull` e `docker compose -f docker-compose.prod.yml up -d --build`, più la rilettura dello schema (vedi `deploy/README.md`, sezione "Cardoscope Business").
