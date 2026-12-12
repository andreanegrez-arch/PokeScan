# Deploy di PokeScan sul server

Tutto gira su un solo server (VPS Ubuntu 24.04) con Docker Compose:

| Servizio | Cosa fa |
| --- | --- |
| `web` | Caddy: HTTPS con certificato Let's Encrypt, l'app React, `/api` inoltrato al backend, accesso con nome e password (beta privata) |
| `api` | FastAPI (riconoscimento carte, prezzi). La stessa immagine esegue i job |
| `db` | PostgreSQL 18, senza porte aperte verso l'esterno |

I job (prezzi Cardmarket, catalogo TCGdex, backup) partono dal cron del server: `deploy/pokescan.cron`.

> **Beta privata.** Le Condizioni di Cardmarket (§9.2) chiedono un accordo scritto per mostrare carte e prezzi su siti esterni. Finché non c'è, il sito resta chiuso con nome e password (`basic_auth` nel `Caddyfile`).

## 1. Primo accesso e messa in sicurezza

Dal PC (PowerShell):

```powershell
ssh root@IP_DEL_SERVER
```

Sul server, cambia subito la password di root:

```bash
passwd
```

Consigliato: accesso con chiave SSH invece della password (vedi in fondo).

## 2. Codice e preparazione del server

```bash
git clone https://github.com/andreanegrez-arch/PokeScan.git /opt/pokescan
bash /opt/pokescan/deploy/setup-server.sh
```

Se il repository è privato, `git clone` chiede nome utente e un *personal access token* di GitHub (non la password), oppure usa una *deploy key*.

## 3. Impostazioni (`.env`)

```bash
cd /opt/pokescan
cp deploy/production.env.example .env
openssl rand -hex 24                     # -> POSTGRES_PASSWORD
docker run --rm caddy:2-alpine caddy hash-password --plaintext 'LA-TUA-PASSWORD'   # -> BASIC_AUTH_HASH
nano .env
```

- `SITE_ADDRESS`: senza dominio, l'IP con i trattini + `.sslip.io` (es. `77-216-186-154.sslip.io`). Con il dominio: il dominio, dopo aver puntato il record DNS `A` sull'IP del server.
- `BASIC_AUTH_HASH`: tra apici singoli, perché contiene il simbolo `$`.

## 4. Dati dal PC al server

Il database del PC ha lo storico prezzi: va copiato, altrimenti si riparte da zero.

Sul PC (PowerShell), esporta il database. PostgreSQL installato su Windows:

```powershell
& "C:\Program Files\PostgreSQL\18\bin\pg_dump.exe" -U postgres -h localhost -Fc -f pokescan.dump pokescan
```

PostgreSQL in Docker (`docker compose up -d` del progetto):

```powershell
docker compose exec -T db pg_dump -U pokescan -d pokescan -Fc > pokescan.dump
```

> In PowerShell 5 il `>` può rovinare i file binari: con Docker, se il ripristino dà errore, usa `docker compose exec db pg_dump -U pokescan -d pokescan -Fc -f /tmp/pokescan.dump` e poi `docker compose cp db:/tmp/pokescan.dump .`

Copialo sul server:

```powershell
scp pokescan.dump root@IP_DEL_SERVER:/opt/pokescan/
```

Sul server, avvia solo il database e ripristina:

```bash
cd /opt/pokescan
docker compose -f docker-compose.prod.yml up -d db
docker compose -f docker-compose.prod.yml exec -T db \
  pg_restore -U pokescan -d pokescan --clean --if-exists --no-owner --no-privileges < pokescan.dump
```

Gli avvisi su ruoli o estensioni già presenti si possono ignorare. Controllo:

```bash
docker compose -f docker-compose.prod.yml exec db psql -U pokescan -d pokescan -c "select count(*) from cards;"
```

**Poi sul PC disattiva i job pianificati di Windows** (prezzi e catalogo): da qui in avanti li fa il server.

```powershell
Disable-ScheduledTask -TaskName "PokeScan - prezzi Cardmarket"
Disable-ScheduledTask -TaskName "PokeScan - catalogo TCGdex"
```

Senza dati dal PC: salta questo punto e, dopo il punto 5, importa il catalogo con
`docker compose -f docker-compose.prod.yml run --rm api python -m jobs.import_catalog` (~15 min).

## 5. Avvio

```bash
cd /opt/pokescan
docker compose -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.prod.yml ps
docker compose -f docker-compose.prod.yml logs -f web    # certificato HTTPS; Ctrl+C per uscire
```

La prima build richiede qualche minuto. Poi apri `https://SITE_ADDRESS` dal telefono.

## 6. Job pianificati

```bash
cp /opt/pokescan/deploy/pokescan.cron /etc/cron.d/pokescan
chmod +x /opt/pokescan/deploy/*.sh
```

Prova subito il job dei prezzi e il backup:

```bash
docker compose -f /opt/pokescan/docker-compose.prod.yml run --rm api python -m jobs.snapshot_prices
/opt/pokescan/deploy/backup-db.sh
```

Log: `/var/log/pokescan/`. Backup: `/var/backups/pokescan/` (14 giorni).

## Uso quotidiano

| Cosa | Comando (in `/opt/pokescan`) |
| --- | --- |
| Pubblicare l'ultima versione da GitHub | `bash deploy/update.sh` |
| Stato | `docker compose -f docker-compose.prod.yml ps` |
| Log dell'API | `docker compose -f docker-compose.prod.yml logs -f api` |
| Log degli account (e codici di accesso, finché manca `BREVO_API_KEY`) | `docker compose -f docker-compose.prod.yml logs -f account` |
| Ripristinare un backup | `docker compose -f docker-compose.prod.yml exec -T db pg_restore -U pokescan -d pokescan --clean --if-exists --no-owner < /var/backups/pokescan/pokescan-AAAA-MM-GG.dump` |

## Copia dei backup sul PC

Se si perde il server si perde anche `/var/backups`: per questo una copia sta anche sul PC.

- **Sul server**, ogni notte, `deploy/backup-db.sh` fa il backup e lo rilegge per intero; solo se si rilegge scrive accanto l'impronta (`pokescan-AAAA-MM-GG.dump.sha256`, SHA-256 del contenuto come SQL).
- **Sul PC**, l'attività pianificata di Windows "Cardoscope backup" (ogni giorno alle 10:00, o appena il PC si riaccende) esegue `deploy/windows/pull-backup.ps1`:
  1. chiede al server se il backup della notte è pronto; se no, non scarica niente;
  2. se il contenuto è uguale all'ultima copia del PC (impronta uguale), si ferma;
  3. scarica l'SQL e controlla che l'impronta coincida;
  4. lo mette nell'archivio **restic** in `%USERPROFILE%\Cardoscope-backup\restic` (fuori da OneDrive): le parti uguali tra un giorno e l'altro sono salvate una volta sola, il resto compresso (zstd, massimo), tutto cifrato. Restano 30 giorni.
- Esito di ogni giorno in `%USERPROFILE%\Cardoscope-backup\backup.log`.
- La password dell'archivio è in `Cardoscope-backup\restic-password.txt`: **copiala nel gestore di password**, senza non si apre l'archivio.
- La chiave `%USERPROFILE%\.ssh\cardoscope_backup` può solo chiedere al server lo stato del backup e scaricarlo (`deploy/send-latest-backup.sh`): non apre una sessione.

Preparazione, una volta, in PowerShell nella cartella del progetto:

```powershell
winget install restic.restic          # poi apri una nuova finestra di PowerShell
ssh-keygen -t ed25519 -f $env:USERPROFILE\.ssh\cardoscope_backup -C cardoscope-backup   # passphrase: Invio due volte (vuota)
Get-Content $env:USERPROFILE\.ssh\cardoscope_backup.pub | ssh root@77.216.186.154 "bash /opt/pokescan/deploy/allow-backup-key.sh"
powershell -ExecutionPolicy Bypass -File deploy\windows\install-backup-task.ps1
```

Ripristino da una copia del PC:

```powershell
powershell -ExecutionPolicy Bypass -File deploy\windows\restore-backup.ps1 -Day AAAA-MM-GG   # senza -Day: la più recente
scp $env:USERPROFILE\pokescan-AAAA-MM-GG.sql root@77.216.186.154:/tmp/
```

poi sul server, in `/opt/pokescan` (l'SQL cancella e ricrea le tabelle):

```bash
docker compose -f docker-compose.prod.yml exec -T db psql -U pokescan -d pokescan -v ON_ERROR_STOP=1 < /tmp/pokescan-AAAA-MM-GG.sql
```

## Statistiche di visita (Umami)

Il servizio `umami` conta le visite senza cookie; pannello su `https://stats.cardoscope.app` (login di Umami). Usa il database `umami` nello stesso PostgreSQL. L'app manda una visita a ogni cambio di pagina (`frontend/src/analytics.ts`), senza il testo delle ricerche; con `WEBSITE_ID` vuoto non manda niente.

Prima installazione, una volta:

1. DNS: record A `stats` → IP del server, dove c'è già il record `app`.
2. In `/opt/pokescan/.env`: `STATS_ADDRESS=stats.cardoscope.app` e `UMAMI_APP_SECRET=` (`openssl rand -hex 32`).
3. Database: `docker compose -f docker-compose.prod.yml exec db createdb -U pokescan umami`
4. `bash deploy/update.sh`, poi su `https://stats.cardoscope.app` accedi con `admin` / `umami`, cambia la password, aggiungi il sito `app.cardoscope.app` e copia il suo ID in `WEBSITE_ID` di `frontend/src/analytics.ts`.

Per non contare le tue visite: nella console del browser su app.cardoscope.app, `localStorage.setItem('umami.disabled', 1)` (su ogni browser che usi).

## Account e email

Il servizio `account` (PHP, cartella `account/`) gestisce l'accesso con un codice di 6 cifre mandato via email e la collezione salvata online. Le sue tabelle (`acct_*`) stanno nello stesso database e finiscono negli stessi backup.

Senza `BREVO_API_KEY` nel `.env` le email non partono: il codice di accesso si legge nel log del servizio `account`. Le email non contengono link, perché Brevo li riscrive per contare i clic. Per spedirle:

1. Crea un account su brevo.com e aggiungi il dominio `cardoscope.app` come mittente (Senders, domains & dedicated IPs → Domains).
2. Aggiungi nel DNS i record che Brevo mostra (codice Brevo, DKIM, DMARC) e aspetta la verifica. Aggiungi il mittente `noreply@cardoscope.app`.
3. Crea una chiave API (SMTP e API → Chiavi API) con il solo permesso di inviare email transazionali e mettila in `/opt/pokescan/.env` come `BREVO_API_KEY=...`. Autorizza l'IP del server in Sicurezza → IP autorizzati.
4. `docker compose -f docker-compose.prod.yml up -d account`

## Cloudflare davanti al sito

I record DNS `@`, `www` e `app` sono "Proxied" (nuvola arancione): il traffico passa da
Cloudflare, che nasconde l'indirizzo del server e ferma attacchi e bot. `stats` resta
"DNS only".

- **SSL/TLS** su "Full (strict)": Cloudflare parla in HTTPS con Caddy e ne controlla il
  certificato. Con "Flexible" il sito va in un giro infinito di redirect.
- **Always Use HTTPS** spento in Cloudflare: lo fa già Caddy, e Let's Encrypt deve poter
  raggiungere Caddy in HTTP per rinnovare i certificati.
- **IP dei visitatori**: dietro Cloudflare le richieste arrivano dagli indirizzi di
  Cloudflare. Il Caddyfile si fida dell'intestazione `CF-Connecting-IP` solo dagli
  indirizzi di Cloudflare (`trusted_proxies`, elenco da https://www.cloudflare.com/ips/,
  da ricontrollare ogni tanto) e la passa ai servizi come `X-Forwarded-For`. Senza,
  il limite di 20 codici all'ora per IP scatterebbe per tutti insieme.
- **Limite di richieste** (Security > Security rules > Rate limiting, 1 regola gratuita):
  percorsi `/api/scan` e `/account/login`, più di 20 richieste in 10 secondi dallo stesso
  IP → blocco per 10 secondi.
- **Turnstile** (anti-robot sul modulo del codice): chiavi `TURNSTILE_SITE_KEY` e
  `TURNSTILE_SECRET_KEY` nel `.env`; vuote = controllo spento.
- **Bot Fight Mode** spento: non ammette eccezioni e bloccherebbe le chiamate dell'app.
- In caso di attacco: Security > Settings > "I'm under attack" per qualche ora.

Dopo una modifica al Caddyfile:

```
docker compose -f docker-compose.prod.yml up -d --force-recreate web
```

## Pubblicità (AdSense) nell'app

Spenta finché AdSense non approva il sito. Le impostazioni stanno nel `.env`
(vedi `production.env.example`) e le legge il servizio account
(`GET /account/config`): per cambiarle basta
`docker compose -f docker-compose.prod.yml up -d account`, senza ricompilare.

1. In AdSense → Annunci → Per unità pubblicitaria crea tre unità **display**
   (risultato della scansione, pagina della carta, scansione in serie) e, se
   vuoi, una **con premio**. Di ognuna copia il numero `data-ad-slot`.
2. Nel `.env`: `ADS_ENABLED=on`, i quattro `ADSENSE_SLOT_…` (uno vuoto = quel
   posto senza annunci). Per provare senza contare impressioni: `ADS_TEST=on`.
3. Riavvia `account`.

Regole nell'app (`frontend/src/scanCounter.ts`, `ads.ts`, `components/AdSlot.tsx`):
le prime 3 scansioni senza annunci (ogni carta della scansione in serie conta
una), poi un banner sotto il risultato, nella pagina della carta e sotto
l'elenco in serie; mai durante la scansione. Il video con premio, se l'utente
lo guarda fino alla fine, dà 10 scansioni senza annunci. Il conteggio sta nel
browser e, con l'account, anche online (tabella `acct_scan_counts`, non scende
mai). Con un ad blocker non compare niente, nemmeno lo spazio vuoto.

## Cardoscope Business (ramo `business`)

Versione per fumetterie e grandi collezionisti: negozio con staff, sessioni di scansione condivise, esportazioni CSV per Cardmarket e CardTrader, piani Gratis/Pro. Progetto completo: `docs/business/`.

1. Sul server, passa al ramo e ricostruisci: `cd /opt/pokescan && git fetch origin && git checkout business && git pull`, poi `docker compose -f docker-compose.prod.yml up -d --build`.
2. Le tabelle del negozio (`biz_*`) si creano da sole all'avvio del servizio `account`; quelle per gli altri giochi (`game_prices`, colonne `game`) vanno aggiunte una volta, rileggendo lo schema (si può rifare: non tocca i dati): `docker compose -f docker-compose.prod.yml exec -T db psql -U pokescan -d pokescan < db/schema.sql`.
3. Abbonamenti: finché `BUSINESS_WEBHOOK_SECRET` è vuoto, tutti i negozi restano Gratis. Il piano Gratis ammette solo il titolare; il Pro (fino a 5 persone, `BUSINESS_PRO_MEMBERS`) permette di invitare i commessi. Finché l'abbonamento non c'è, il Pro si dà a mano:
   - elenco dei negozi: `docker compose -f docker-compose.prod.yml exec -T account php /var/www/bin/shop-plan.php list`
   - Pro a un negozio, con l'email del titolare (o l'id del negozio) e, se vuoi, l'ultimo giorno incluso: `docker compose -f docker-compose.prod.yml exec -T account php /var/www/bin/shop-plan.php pro titolare@esempio.it 2027-03-31`
   - di nuovo Gratis: `... shop-plan.php free titolare@esempio.it` (chi è già nel negozio resta; si bloccano solo i nuovi inviti).

   Gli inviti partono da Brevo con mittente "Cardoscope Business" e l'indirizzo di supporto (`SUPPORT_EMAIL`, di base info@cardoscope.app): se il commesso risponde, scrive al supporto. L'indirizzo dev'essere tra i mittenti approvati in Brevo (Impostazioni → Mittenti, domini, IP). Nella mail ci sono il link che apre l'invito (`https://<sito>/business?invito=<codice>`), il codice da scrivere a mano e l'email del titolare.
4. Team (avatar 2D scelti da ciascuno, mappa del negozio con il capo in alto: guarda l'orologio quando nessuno ha scansionato da mezz'ora, esulta quando si spunta un compito; clip "Hai sbloccato un nuovo badge!"; formazione della squadra; campanella con il numero di avvisi, badge e chiamate in attesa). Il titolare apre "Team" nella pagina del negozio (numeri e classifiche dello staff, cartellini, caffè, agenda, straordinari, chiamate); ogni commesso vede "La mia giornata". Le tabelle `biz_team_*` si creano da sole all'avvio del servizio `account`. Le chiamate "Chiama il capo" arrivano anche per email al titolare, dal mittente di supporto.
5. CardTrader come canale di vendita (Pro): in "Profilo e collegamenti" il titolare incolla il token API del **suo** account CardTrader (su CardTrader: Impostazioni › API). Il token viene salvato cifrato, quindi serve `BUSINESS_SECRET_KEY` nel `.env`. Dal riquadro si possono leggere gli ordini, pubblicare dal magazzino, importare lo stock esistente e stampare il report dell'account. Gli ordini nuovi arrivano anche da soli ogni 5 minuti (servizio `account-worker`). Quando cambia lo stock in Cardoscope, la quantità su CardTrader si aggiorna; a zero copie l'annuncio viene tolto. Gli ordini CardTrader Zero sono da verificare con i primi ordini veri. Questo token non c'entra con `CARDTRADER_TOKEN` del server, che serve solo a leggere i prezzi.
6. Per tornare all'app di prima: `git checkout main` e di nuovo `up -d --build`. Le tabelle nuove restano, ma non danno fastidio.

## Accesso con chiave SSH (consigliato)

Sul PC:

```powershell
ssh-keygen -t ed25519
type $env:USERPROFILE\.ssh\id_ed25519.pub | ssh root@IP_DEL_SERVER "mkdir -p ~/.ssh && cat >> ~/.ssh/authorized_keys"
ssh root@IP_DEL_SERVER     # ora entra senza password
```

Solo dopo aver verificato che la chiave funziona, sul server disattiva l'accesso con password:

```bash
printf 'PasswordAuthentication no\nPermitRootLogin prohibit-password\n' > /etc/ssh/sshd_config.d/10-pokescan.conf
systemctl reload ssh
```

Tieni una seconda sessione SSH aperta mentre lo fai: se qualcosa va storto, hai ancora accesso. In emergenza c'è la console VNC nel pannello Contabo.

### Vendite, gestionale e social (sempre ramo `business`)

Novità per il server: un secondo contenitore, `account-worker` (coda verso i
gestionali, eBay ogni 5 minuti, numeri dei social), e l'immagine `account`
con le estensioni MySQL e immagini (il primo build è più lungo).

1. Una chiave per cifrare password e token, da creare **una volta sola** e
   non cambiare più. Sul server genera e scrivila nel file `.env` tu:

```
root@vmi3813282:/opt/pokescan# openssl rand -base64 32
```

   poi in `.env`: `BUSINESS_SECRET_KEY=` seguito dal valore.
2. Facoltative, quando ci sono: chiavi delle app eBay, Meta, Twitch, Google,
   `SOCIAL_AI_KEY` (vedi `production.env.example`). Senza, tutto funziona in
   simulazione e i post si scrivono con i modelli fissi.
3. Schema e build come per il ramo `business` (sopra); le tabelle nuove si
   creano da sole all'avvio dell'account service.
4. Prova: `docker compose -f docker-compose.prod.yml logs -f account-worker`.

Simulazione completa su un database di prova (non quello di produzione): vedi
`docs/business/vendite-gestionale-social.md`, sezione "Prove".


## Set giapponesi e nomi italiani EX–HGSS

L'import del catalogo del lunedì scarica anche i set giapponesi (`region = 'ja'`, id con `ja:`) e alla fine ricava i nomi mancanti (`jobs/derived_names.py`). Dopo l'aggiornamento, una volta sola:

1. rileggere lo schema (colonne `sets.region` e `card_translations.origin`; si può rifare, non tocca i dati):
   `docker compose -f docker-compose.prod.yml exec -T db psql -U pokescan -d pokescan < db/schema.sql`
2. lanciare l'import a mano invece di aspettare lunedì (la prima volta legge circa 13.000 pagine di carte giapponesi: 10–20 minuti):
   `docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.import_catalog`

Solo i nomi, senza reimportare: `docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.derived_names`.


## Impronte delle illustrazioni: automatiche per le carte nuove

Ogni lunedì, dopo l'import del catalogo, il server calcola le impronte delle carte che non ce l'hanno ancora (set nuovi, promo nuove): `jobs.build_fingerprints --new`, log in `/var/log/pokescan/fingerprints.log`. Le immagini vengono da pokemontcg.io; se lì la carta non c'è, da TCGdex. Le impronte stanno nel volume `fingerprints` (riempito dall'immagine la prima volta, poi aggiornato dal server): l'app vede i file nuovi da sola.

Se la fonte delle immagini non risponde (server irraggiungibile, errori, troppe richieste, download interrotto) quelle carte vengono riprovate 2 volte a 30 minuti di distanza (`--retries`, `--retry-wait`); se falliscono ancora le riprova il lunedì dopo. Le carte che un'immagine non ce l'hanno da nessuna parte restano in attesa, senza contare come errore. Alla fine c'è la conferma: ogni carta aggiunta deve risultare nel file della sua edizione e viene riconosciuta su una foto di prova della sua immagine. Il riepilogo `Confirmation:` sta in fondo al log. Codice d'uscita: 0 tutto fatto, 3 carte rimandate alla prossima volta (fonte in errore), 4 una carta calcolata ma non trovata nel file (da guardare).

Dopo l'aggiornamento, una volta sola:

1. `docker compose -f docker-compose.prod.yml up -d --build` (crea il volume `fingerprints`);
2. `cp /opt/pokescan/deploy/pokescan.cron /etc/cron.d/pokescan` (il lunedì dopo l'import parte anche il calcolo);
3. il primo calcolo a mano: `docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.build_fingerprints --new`.

Prova per serie (non scrive niente; 4 carte per set, foto simulate): `docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.build_fingerprints --test-series 4 > /root/test-serie.txt 2> /root/test-serie.log`, poi `head -30 /root/test-serie.txt`.

Le impronte rifatte sul PC e messe nel repository non arrivano più da sole al volume: per ripartire da quelle del repository, `docker volume rm pokescan_fingerprints` (a servizi fermi) e poi `up -d`.

## Prezzi per condizione: raccolta da CardTrader

Ogni giorno alle 04:20 il server salva, dalle offerte di CardTrader, i prezzi per condizione delle nostre carte: `jobs.snapshot_cardtrader`, log in `/var/log/pokescan/cardtrader.log`.
- Per ogni carta, variante (normale/reverse), prima edizione, condizione e lingua salva tre dati: il prezzo più basso, il prezzo d'ingresso (mediana delle 5 offerte più economiche) e il numero di offerte e copie.
- Non salva le singole offerte né i venditori.
- Lascia fuori le offerte gradate, firmate, alterate, sigillate e quelle non in euro.
- Come per Cardmarket, si salvano solo le variazioni.

Ogni lunedì alle 10:30 `jobs.import_cardtrader` ricollega le carte di CardTrader alle nostre tramite l'id Cardmarket.

Se CardTrader non risponde per un'espansione, si riprova 2 volte a 10 minuti di distanza; se fallisce ancora, i suoi prezzi restano quelli dell'ultimo salvataggio. In fondo al riepilogo c'è la conferma: i prezzi del giorno riletti dal database devono essere uguali a quelli letti da CardTrader.

Codice d'uscita: 0 tutto fatto, 3 espansioni non lette (riprovate il giorno dopo), 4 conferma fallita (da guardare), 1 token mancante o rifiutato.

Il token sta nel `.env` come `CARDTRADER_TOKEN`. I prezzi raccolti per ora non si vedono nell'app: arrivano con la fase 2 (vedi il progetto "prezzi per condizione").

La prima volta:

1. rileggere lo schema (tabelle `cardtrader_*`; si può rifare, non tocca i dati): `docker compose -f docker-compose.prod.yml exec -T db psql -U pokescan -d pokescan < db/schema.sql`;
2. `cp /opt/pokescan/deploy/pokescan.cron /etc/cron.d/pokescan`;
3. collegamento: `docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.import_cardtrader`;
4. primo giorno di prezzi: `docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.snapshot_cardtrader`.
