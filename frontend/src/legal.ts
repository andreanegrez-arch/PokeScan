// Privacy policy and terms of use, in both languages. A paragraph is a string,
// a bulleted list an array of strings. Web addresses become links by themselves.
// When the text changes, change UPDATED too.
import type { Lang } from './api/client'

export const CONTACT_EMAIL = 'info@cardoscope.app'
const UPDATED = { it: '19 dicembre 2026', en: '19 December 2026' }

/** The version of the Cardoscope Business terms: the same as BUSINESS_TERMS_VERSION in account/src/business.php. */
export const BUSINESS_TERMS_VERSION = '2026-12-16'

/** `id`: an anchor to link to (/terms#business). */
export type LegalSection = { title: string; id?: string; body: (string | string[])[] }
export type LegalDoc = { title: string; updated: string; intro: string; sections: LegalSection[] }

const privacyIt: LegalDoc = {
  title: 'Informativa sulla privacy',
  updated: UPDATED.it,
  intro:
    'Questa informativa spiega quali dati personali tratta Cardoscope (l’app su ' +
    'app.cardoscope.app, il sito cardoscope.app e Cardoscope Business, lo strumento per i ' +
    'negozi), perché, per quanto tempo e quali sono i ' +
    'tuoi diritti, secondo il Regolamento UE 2016/679 (GDPR).',
  sections: [
    {
      title: 'Chi è il titolare',
      body: [
        `Andrea Negretti, persona fisica, Gallarate (VA), Italia. Per qualsiasi domanda o ` +
          `richiesta sui tuoi dati: ${CONTACT_EMAIL}.`,
      ],
    },
    {
      title: 'Usare l’app senza account',
      body: [
        'Puoi scansionare e cercare carte senza registrarti. In questo caso:',
        [
          'le foto che scatti o carichi vengono inviate al nostro server, elaborate in memoria ' +
            'per riconoscere la carta e stimarne le condizioni, e poi scartate: non le salviamo, ' +
            'né salviamo il risultato della scansione;',
          'il testo che cerchi viene usato solo per rispondere alla ricerca e non viene salvato;',
          'la collezione, se la usi senza account, resta solo nel tuo browser (archiviazione ' +
            'locale del dispositivo): noi non la riceviamo.',
        ],
        'Base giuridica: fornirti il servizio che chiedi (art. 6, par. 1, lett. b GDPR).',
      ],
    },
    {
      title: 'Account e collezione online',
      body: [
        'Se crei un account per salvare la collezione online trattiamo:',
        [
          'il tuo indirizzo email, la lingua scelta e la data di registrazione;',
          'la tua collezione: carte, versioni, condizioni, quantità, prezzi pagati e data di ' +
            'aggiunta, come li inserisci tu.',
        ],
        'Base giuridica: fornirti il servizio dell’account (art. 6, par. 1, lett. b GDPR). ' +
          'L’email è necessaria per creare l’account; senza account il resto dell’app funziona.',
        'Per accedere ti mandiamo via email un codice di 6 cifre. Del codice conserviamo solo ' +
          'una versione cifrata (non leggibile), insieme all’indirizzo IP da cui è stato ' +
          'chiesto e all’ora, per limitare i tentativi di abuso (al massimo pochi codici ' +
          'all’ora). Base giuridica: il nostro legittimo interesse a proteggere il servizio e ' +
          'gli account (art. 6, par. 1, lett. f GDPR).',
      ],
    },
    {
      title: 'Profilo da allenatore, badge e wishlist',
      id: 'profilo',
      body: [
        'Al primo accesso ti chiediamo di presentarti. Trattiamo:',
        [
          'obbligatori: nome o soprannome, data di nascita e provincia (o “fuori Italia”);',
          'facoltativi: sesso (anche “preferisco non dirlo”), da quanto giochi o collezioni, cosa ' +
            'ti interessa (collezionare, giocare, scambiare), quali giochi ti interessano (Pokémon, ' +
            'Magic, One Piece, Yu-Gi-Oh!), il tuo Pokémon preferito (una carta ' +
            'del catalogo), una foto o un avatar disegnato;',
          'la wishlist: le carte che cerchi e, se lo indichi, il prezzo massimo;',
          'i badge: li calcoliamo da ciò che fai nell’app (carte in collezione, set completati, ' +
            'scansioni, annunci, wishlist) e da ciò che scrivi nel profilo; conserviamo il livello ' +
            'più alto raggiunto.',
        ],
        'Perché: la data di nascita serve a verificare l’età minima di 14 anni (sul profilo ' +
          'mostriamo solo la fascia d’età); la provincia serve, più avanti, a contare quanti ' +
          'collezionisti ci sono in una zona; gli altri dati servono al tuo profilo, ai badge e ' +
          'alla wishlist. Base giuridica: fornirti il servizio che hai chiesto (art. 6, par. 1, ' +
          'lett. b GDPR). Non mostriamo questi dati ad altri utenti né ai negozi, e non li usiamo ' +
          'per pubblicità o offerte: se un giorno lo proporremo, ti chiederemo un consenso a ' +
          'parte, e solo se hai almeno 18 anni.',
        'La foto: la ritagliamo quadrata, la riduciamo a 512 pixel e la ridisegniamo, così non ' +
          'conserviamo i dati nascosti nel file (per esempio il luogo in cui è stata scattata). ' +
          'Puoi toglierla quando vuoi.',
        'Puoi cambiare tutto dalla pagina Profilo. Profilo, foto, badge e wishlist si cancellano ' +
          'con l’account.',
      ],
    },
    {
      title: 'Annunci di vendita',
      body: [
        'Se metti in vendita una carta, salviamo il link dell’annuncio su Subito.it, Vinted o Cardmarket, il ' +
          'prezzo e la condizione che indichi, la carta e le date di pubblicazione e scadenza, ' +
          'collegati al tuo account. Chiunque apra la pagina della carta vede il link, il prezzo, ' +
          'la condizione e la data, non il tuo indirizzo email; aprendo il link si arriva al tuo ' +
          'annuncio sul sito esterno, con i dati che lì hai reso pubblici.',
        'Se segnali un annuncio, salviamo la segnalazione (motivo e data) collegata al tuo account, ' +
          'per evitare segnalazioni ripetute; chi ha pubblicato l’annuncio non sa chi l’ha ' +
          'segnalato.',
        'Base giuridica: fornirti il servizio (art. 6, par. 1, lett. b GDPR) e, per le ' +
          'segnalazioni, il nostro legittimo interesse a tenere il servizio sicuro e a gestire i ' +
          'contenuti illeciti (art. 6, par. 1, lett. f GDPR).',
      ],
    },
    {
      title: 'Cardoscope Business (negozi)',
      body: [
        'Cardoscope Business è lo strumento con cui un negozio gestisce magazzino, acquisti, ' +
          'vendite, ordini, canali di vendita, social, archivio dei documenti e staff.',
        'Per l’account di chi usa Business (titolare del negozio e staff: email e accessi) e per ' +
          'l’abbonamento il titolare del trattamento siamo noi. Per i dati che il negozio inserisce ' +
          'o collega il titolare è il negozio: noi li trattiamo per suo conto, come responsabili ' +
          'del trattamento (art. 28 GDPR), secondo l’accordo che fa parte dei termini di Business. ' +
          'Sono, in particolare:',
        [
          'staff del negozio: email, numero nello staff, avatar scelto dalla persona, giorni in cui ' +
          'apre la pagina del negozio, numeri del lavoro fatto nell’app nel mese in corso (carte ' +
          'scansionate, vendite, spedizioni, compiti dell’agenda), straordinari, avvisi e chiamate, ' +
          'obiettivi e bonus, conferme di lettura dei documenti; il medagliere lo vede solo la ' +
          'persona. Il negozio li usa per organizzare il lavoro e, se vuole, per dare premi: i ' +
          'termini di Business gli vietano di usarli per contestazioni o sanzioni disciplinari;',
          'clienti degli ordini: nome o nome utente e paese, righe dell’ordine, pagamento, ' +
          'spedizione e tracciamento, resi e contestazioni;',
          'venditori privati da cui il negozio compra: nome e documento d’identità, conservato ' +
          'cifrato;',
          'credenziali delle piattaforme e del gestionale che il negozio collega, conservate ' +
          'cifrate e mai mostrate;',
          'file dell’archivio del negozio (documenti, backup del magazzino, riepiloghi di presenze ' +
          'e straordinari) e file d’inventario importati.',
        ],
        'Se lavori in un negozio o ne sei cliente, per questi dati rivolgiti al negozio; se ' +
          'scrivi a noi, giriamo la richiesta al negozio e lo aiutiamo a rispondere.',
        'Personale e Lavoro. Chi fa parte di un negozio sceglie a ogni accesso dove entrare: ' +
          'nell’area Personale ci sono solo la sua collezione, le scansioni e gli annunci; ' +
          'nell’area Lavoro solo il negozio. Per passare all’altra si esce e si rientra. La ' +
          'separazione è controllata dal server e dal database: il negozio non vede l’area ' +
          'Personale delle persone che ci lavorano, e ogni negozio vede solo i propri dati.',
        'Pass dipendente. Chi lavora in un negozio con piano Pro attivo, partita IVA indicata e ' +
          'attività nell’ultimo mese non vede pubblicità nell’area Personale. Per saperlo usiamo ' +
          'solo il fatto che fai parte del negozio e lo stato del suo piano.',
        'Base giuridica: per l’account, l’abbonamento e il pass, fornirti il servizio (art. 6, ' +
          'par. 1, lett. b GDPR); per i dati trattati per conto del negozio, le basi le stabilisce ' +
          'il negozio come titolare.',
      ],
    },
    {
      title: 'Cookie e archiviazione nel browser',
      body: [
        'Pubblicità a parte (vedi sotto), Cardoscope usa solo strumenti tecnici, necessari al ' +
          'funzionamento, per cui non serve ' +
          'il consenso:',
        [
          'il cookie “cs_session”, solo se accedi con un account: tiene aperta la sessione ' +
            'per 90 giorni o finché non esci;',
          'l’archiviazione locale del browser, per ricordare la lingua scelta e la collezione ' +
            'sul dispositivo;',
          'l’archiviazione locale del browser, per contare le scansioni fatte (le prime 3 sono ' +
            'senza pubblicità) e quelle senza pubblicità ottenute guardando un video. Se accedi ' +
            'con un account, il conteggio è salvato anche online, così vale su tutti i tuoi ' +
            'dispositivi; viene cancellato con l’account.',
        ],
        'I cookie pubblicitari di Google si usano solo con il tuo consenso: vedi “Pubblicità”. ' +
          'Le statistiche di visita (sotto) non usano cookie e non salvano niente nel tuo browser.',
      ],
    },
    {
      title: 'Pubblicità',
      body: [
        'Per coprire i costi del servizio, sul sito e nell’app possono comparire annunci forniti ' +
          'da Google AdSense (Google Ireland Limited). Google e i suoi partner pubblicitari usano ' +
          'cookie e tecnologie simili per mostrare gli annunci, evitare che si ripetano, misurarne ' +
          'i risultati, contrastare le frodi e, solo se lo accetti, personalizzarli in base alle ' +
          'tue visite a questo e ad altri siti.',
        'Alla prima visita un messaggio di consenso, gestito con lo strumento certificato di ' +
          'Google, ti permette di accettare, rifiutare o scegliere per quali scopi e con quali ' +
          'partner. Se rifiuti, Google può mostrare solo annunci limitati, senza cookie ' +
          'pubblicitari. Puoi cambiare scelta quando vuoi dal link “Impostazioni privacy e ' +
          'cookie” in fondo alla pagina.',
        'Per gli annunci Google tratta i dati come titolare autonomo, secondo la propria ' +
          'informativa; i dati possono passare negli Stati Uniti con le garanzie previste dal ' +
          'GDPR. Come Google usa i dati dei siti che usano i suoi servizi: ' +
          'https://policies.google.com/technologies/partner-sites. Puoi gestire gli annunci ' +
          'personalizzati di Google su https://adssettings.google.com.',
        'Base giuridica: il tuo consenso (art. 6, par. 1, lett. a GDPR), che puoi revocare in ' +
          'qualsiasi momento senza conseguenze sull’uso di Cardoscope.',
      ],
    },
    {
      title: 'Statistiche di visita',
      body: [
        'Per capire quanto viene usata l’app contiamo le visite con Umami, un programma installato ' +
          'sul nostro stesso server: i dati non vanno a terzi. Umami non usa cookie e non salva ' +
          'niente nel tuo browser.',
        'Per ogni pagina vista registra: la pagina (senza il testo delle ricerche), il sito da cui ' +
          'arrivi, il tipo di browser, sistema operativo e dispositivo, la dimensione dello ' +
          'schermo, la lingua e il paese e l’area approssimativi, ricavati dall’indirizzo IP. ' +
          'L’indirizzo IP non viene salvato: serve solo, nel momento della visita, a ricavare il ' +
          'paese e un codice anonimo che cambia ogni giorno, per contare i visitatori senza ' +
          'riconoscerli. I dati non permettono di identificarti e li guardiamo solo in forma ' +
          'aggregata.',
        'Base giuridica: il nostro legittimo interesse a capire come viene usata l’app e a ' +
          'migliorarla (art. 6, par. 1, lett. f GDPR). Se il tuo browser chiede di non essere ' +
          'tracciato (“Do Not Track”), le statistiche non partono.',
      ],
    },
    {
      title: 'Sicurezza e protezione dagli abusi',
      body: [
        'Il traffico verso l’app passa da Cloudflare, che protegge il server da attacchi e da ' +
          'traffico automatico: Cloudflare vede il tuo indirizzo IP e i dati tecnici delle ' +
          'richieste, e li tratta per nostro conto solo a questo scopo.',
        'Quando chiedi il codice di accesso, Cloudflare Turnstile controlla che a chiederlo sia ' +
          'una persona e non un programma automatico. Il controllo usa segnali tecnici del ' +
          'browser e di solito non ti chiede nulla; non serve a fini pubblicitari.',
        'Base giuridica: il nostro legittimo interesse a proteggere il servizio e chi lo usa ' +
          '(art. 6, par. 1, lett. f GDPR).',
      ],
    },
    {
      title: 'A chi affidiamo i dati',
      body: [
        'Ci serviamo di questi fornitori, che trattano i dati per nostro conto e solo per lo ' +
          'scopo indicato:',
        [
          'Contabo GmbH (Germania): il server su cui girano l’app e il database, in un data ' +
            'center in Germania;',
          'Sendinblue SAS – Brevo (Francia): l’invio delle email con il codice di accesso; ' +
            'riceve il tuo indirizzo email e il testo del messaggio;',
          'Cloudflare, Inc. (Stati Uniti): la protezione del sito e il controllo anti-robot ' +
            'Turnstile (vedi “Sicurezza e protezione dagli abusi”).',
        ],
        'Per Cardoscope Business, le piattaforme che il negozio decide di collegare (eBay, ' +
          'Cardmarket, CardTrader, Instagram, Facebook, Discord, Twitch, YouTube e il gestionale ' +
          'del negozio) ricevono i dati necessari a vendere, spedire o pubblicare e li trattano ' +
          'come titolari autonomi, con le loro informative.',
        'Le immagini delle carte vengono caricate dal tuo browser direttamente dai cataloghi ' +
          'indipendenti da cui provengono: TCGdex (https://tcgdex.dev) per Pokémon e Scryfall ' +
          '(https://scryfall.com) per Magic: The Gathering. Come ogni sito, ricevono il tuo ' +
          'indirizzo IP e i dati tecnici del browser. I pulsanti “Apri su Cardmarket” ' +
          'portano al sito di Cardmarket, che ha una sua informativa.',
        'Il server e il database sono nell’Unione europea. Cloudflare è un’azienda ' +
          'statunitense: i dati che tratta possono passare negli Stati Uniti, con le garanzie ' +
          'previste dal GDPR (EU-U.S. Data Privacy Framework e clausole contrattuali standard). ' +
          'Non vendiamo né cediamo i tuoi dati a nessuno.',
      ],
    },
    {
      title: 'Per quanto tempo',
      body: [
        [
          'account e collezione online: finché non elimini l’account;',
          'profilo, foto, badge e wishlist: finché non li cambi o elimini l’account;',
          'codici di accesso, con l’indirizzo IP: cancellati automaticamente circa 24 ore dopo ' +
            'la scadenza (il codice vale 15 minuti);',
          'sessioni: 90 giorni, o fino a quando esci;',
          'annunci: visibili 30 giorni (rinnovabili); quando scadono, vengono venduti, rimossi o ' +
            'nascosti, sono cancellati dopo altri 30 giorni insieme alle loro segnalazioni;',
          'copie di sicurezza del database: 14 giorni sul server e 30 giorni in una copia che il ' +
            'titolare conserva su un proprio computer in Italia; i dati che elimini spariscono ' +
            'anche dalle copie entro 30 giorni;',
          'foto delle scansioni: non conservate;',
          'Cardoscope Business, dati del Team: solo il mese in corso. A inizio mese quelli dei mesi ' +
            'precedenti sono cancellati; se l’1 è domenica o festa nazionale, alle 19 del primo ' +
            'giorno lavorativo successivo. Prima, il riepilogo di presenze, straordinari e bonus va ' +
            'nell’archivio del negozio, dove resta 5 anni (come il libro unico del lavoro). Quando ' +
            'una persona lascia il negozio, il suo riepilogo va subito nell’archivio e i suoi dati ' +
            'del Team sono cancellati;',
          'Business, file d’inventario importati: il contenuto del file è cancellato 30 giorni dopo ' +
            'l’import (restano le quantità entrate in magazzino); un’anteprima mai importata dopo 7 ' +
            'giorni;',
          'Business, archivio del negozio: i file restano finché il negozio li tiene, e non si ' +
            'possono togliere prima della data di conservazione che il negozio indica; backup del ' +
            'magazzino: gli ultimi 12, o quanti ne sceglie il negozio; fotografie del magazzino: le ' +
            'ultime 10;',
          'Business, tutti i dati del negozio: finché il negozio esiste. Il titolare può scaricarne ' +
            'in ogni momento un backup completo dall’Archivio; se elimina il suo account, il negozio ' +
            'e tutti i suoi dati sono cancellati subito, e dalle copie di sicurezza entro 30 giorni.',
        ],
        'I registri tecnici del server riportano solo errori e malfunzionamenti, non le ' +
          'singole visite, e vengono sovrascritti automaticamente.',
      ],
    },
    {
      title: 'I tuoi diritti',
      body: [
        'Puoi chiedere in ogni momento di accedere ai tuoi dati, correggerli, cancellarli, ' +
          'limitarne il trattamento, riceverli in un formato leggibile (portabilità) e ' +
          'opporti al trattamento basato sul legittimo interesse.',
        'Dall’app puoi già esportare la collezione in CSV ed eliminare l’account e tutti i ' +
          'dati collegati (pagina Collezione → “Elimina account”). Per il resto scrivi a ' +
          `${CONTACT_EMAIL}: rispondiamo entro un mese.`,
        'Il titolare di un negozio può scaricare in ogni momento tutti i dati del negozio ' +
          '(Archivio → Backup). Per i dati che un negozio tratta su di te (se ci lavori o ne sei ' +
          'cliente) rivolgiti al negozio.',
        'Hai anche il diritto di presentare reclamo al Garante per la protezione dei dati ' +
          'personali (https://www.garanteprivacy.it).',
      ],
    },
    {
      title: 'Minori',
      body: [
        'Per creare un account bisogna avere almeno 14 anni. Chi ha meno di 14 anni può usare ' +
          'l’app senza account. Se scopriamo un account di una persona più giovane, lo ' +
          'eliminiamo.',
      ],
    },
    {
      title: 'Stima delle condizioni',
      body: [
        'La stima delle condizioni della carta è calcolata in automatico dalle foto ed è solo ' +
          'indicativa: non produce effetti giuridici e non è una decisione che ti riguarda ' +
          'come persona.',
      ],
    },
    {
      title: 'Modifiche',
      body: [
        'Se cambiamo questa informativa aggiorniamo la data in alto; per i cambiamenti ' +
          'importanti avvisiamo nell’app e, se hai un account, via email.',
      ],
    },
  ],
}

const privacyEn: LegalDoc = {
  title: 'Privacy policy',
  updated: UPDATED.en,
  intro:
    'This policy explains which personal data Cardoscope (the app at app.cardoscope.app, ' +
    'the website cardoscope.app and Cardoscope Business, the tool for shops) processes, why, ' +
    'for how long, and ' +
    'what your rights are, under the EU General Data Protection Regulation 2016/679 (GDPR). ' +
    'The Italian version prevails.',
  sections: [
    {
      title: 'Who is responsible',
      body: [
        `Andrea Negretti, private individual, Gallarate (VA), Italy. For any question or ` +
          `request about your data: ${CONTACT_EMAIL}.`,
      ],
    },
    {
      title: 'Using the app without an account',
      body: [
        'You can scan and search for cards without signing up. In that case:',
        [
          'the photos you take or upload are sent to our server, processed in memory to ' +
            'recognize the card and estimate its condition, then discarded: we store neither ' +
            'the photos nor the scan result;',
          'what you search for is only used to answer the search and is not stored;',
          'the collection, if you use it without an account, stays in your browser only (the ' +
            'device’s local storage): we never receive it.',
        ],
        'Legal basis: providing the service you ask for (Art. 6(1)(b) GDPR).',
      ],
    },
    {
      title: 'Account and online collection',
      body: [
        'If you create an account to save your collection online, we process:',
        [
          'your e-mail address, chosen language and sign-up date;',
          'your collection: cards, printings, conditions, quantities, prices paid and date ' +
            'added, as you enter them.',
        ],
        'Legal basis: providing the account service (Art. 6(1)(b) GDPR). The e-mail address is ' +
          'needed to create an account; without one, the rest of the app works.',
        'To sign in we e-mail you a 6-digit code. We keep only an unreadable (hashed) version ' +
          'of the code, with the IP address that asked for it and the time, to limit abuse (a ' +
          'few codes per hour at most). Legal basis: our legitimate interest in protecting the ' +
          'service and the accounts (Art. 6(1)(f) GDPR).',
      ],
    },
    {
      title: 'Trainer profile, badges and wishlist',
      id: 'profilo',
      body: [
        'At your first sign-in we ask you to introduce yourself. We process:',
        [
          'required: name or nickname, date of birth and province (or “outside Italy”);',
          'optional: sex (including “prefer not to say”), how long you have played or collected, ' +
            'what you are into (collecting, playing, trading), which games you are into (Pokémon, ' +
            'Magic, One Piece, Yu-Gi-Oh!), your favourite Pokémon (a card of the ' +
            'catalogue), a photo or a drawn avatar;',
          'the wishlist: the cards you are looking for and, if you set it, the highest price;',
          'the badges: worked out from what you do in the app (cards in the collection, sets ' +
            'completed, scans, listings, wishlist) and from your profile; we keep the highest level ' +
            'reached.',
        ],
        'Why: the date of birth checks the minimum age of 14 (the profile shows only your age ' +
          'range); the province will later let us count how many collectors there are in an ' +
          'area; the rest serves your profile, badges and wishlist. Legal basis: providing the ' +
          'service you asked for (Art. 6(1)(b) GDPR). We do not show these details to other users ' +
          'or to shops, and we do not use them for advertising or offers: if we ever propose it, ' +
          'we will ask for a separate consent, and only if you are at least 18.',
        'The photo: we crop it square, shrink it to 512 pixels and redraw it, so we keep none of ' +
          'the data hidden in the file (such as where it was taken). You can remove it at any ' +
          'time.',
        'You can change everything from the Profile page. Profile, photo, badges and wishlist ' +
          'are deleted with the account.',
      ],
    },
    {
      title: 'Listings',
      body: [
        'If you put a card up for sale, we store the link of your listing on Subito.it, Vinted or Cardmarket, ' +
          'the price and condition you give, the card and the publication and expiry dates, ' +
          'linked to your account. Anyone opening the card’s page sees the link, price, condition ' +
          'and date, not your e-mail address; the link leads to your listing on the other site, ' +
          'with whatever you made public there.',
        'If you report a listing, we store the report (reason and date) linked to your account, ' +
          'to prevent repeated reports; the seller does not learn who reported it.',
        'Legal basis: providing the service (Art. 6(1)(b) GDPR) and, for reports, our legitimate ' +
          'interest in keeping the service safe and handling illegal content (Art. 6(1)(f) GDPR).',
      ],
    },
    {
      title: 'Cardoscope Business (shops)',
      body: [
        'Cardoscope Business is the tool a shop uses to run its stock, purchases, sales, orders, ' +
          'sales channels, social media, document archive and staff.',
        'For the account of whoever uses Business (shop owner and staff: e-mail and sign-ins) and ' +
          'for the subscription, we are the controller. For the data a shop enters or connects, the ' +
          'shop is the controller: we process it on the shop’s behalf, as processor (Art. 28 GDPR), ' +
          'under the agreement that is part of the Business terms. In particular:',
        [
          'shop staff: e-mail, staff number, avatar chosen by the person, days they open the shop ' +
          'page, figures of the work done in the app in the current month (cards scanned, sales, ' +
          'shipments, agenda tasks), overtime, alerts and calls, targets and bonuses, read receipts ' +
          'of documents; only the person sees their trophy case. The shop uses them to organize ' +
          'work and, if it wishes, to give rewards: the Business terms forbid using them for ' +
          'disciplinary charges or sanctions;',
          'order customers: name or username and country, order lines, payment, shipping and ' +
          'tracking, returns and disputes;',
          'private sellers the shop buys from: name and identity document, stored encrypted;',
          'credentials of the platforms and management software the shop connects, stored encrypted ' +
          'and never shown;',
          'files in the shop’s archive (documents, stock backups, presence and overtime summaries) ' +
          'and imported inventory files.',
        ],
        'If you work in a shop or are its customer, contact the shop about this data; if you ' +
          'write to us, we forward the request to the shop and help it answer.',
        'Personal and Work. Whoever belongs to a shop chooses at every sign-in where to go: the ' +
          'Personal area holds only their collection, scans and listings; the Work area only the ' +
          'shop. To switch, you sign out and in again. The server and the database enforce the ' +
          'separation: the shop does not see the Personal area of the people who work there, and ' +
          'each shop sees only its own data.',
        'Employee pass. Whoever works in a shop with an active Pro plan, a VAT number and ' +
          'activity in the last month sees no ads in the Personal area. To know it we only use the ' +
          'fact that you belong to the shop and the state of its plan.',
        'Legal basis: for the account, the subscription and the pass, providing the service (Art. ' +
          '6(1)(b) GDPR); for data processed on a shop’s behalf, the shop sets the bases as ' +
          'controller.',
      ],
    },
    {
      title: 'Cookies and browser storage',
      body: [
        'Advertising aside (see below), Cardoscope only uses technical tools needed for it to ' +
          'work, which need no consent:',
        [
          'the “cs_session” cookie, only if you sign in: it keeps you signed in for 90 days or ' +
            'until you sign out;',
          'the browser’s local storage, to remember your language and the collection on the ' +
            'device;',
          'the browser’s local storage, to count the scans you made (the first 3 are without ' +
            'ads) and the ad-free ones earned by watching a video. If you sign in, the count is ' +
            'also saved online, so it applies on all your devices; it is deleted with the account.',
        ],
        'Google’s advertising cookies are only used with your consent: see “Advertising”. ' +
          'Visit statistics (below) use no cookies and store nothing in your browser.',
      ],
    },
    {
      title: 'Advertising',
      body: [
        'To cover the service’s costs, ads provided by Google AdSense (Google Ireland Limited) ' +
          'may appear on the website and in the app. Google and its advertising partners use ' +
          'cookies and similar technologies to show ads, avoid repeating them, measure their ' +
          'results, fight fraud and, only if you accept, personalize them based on your visits ' +
          'to this and other websites.',
        'On your first visit a consent message, run with Google’s certified tool, lets you ' +
          'accept, refuse or choose which purposes and partners you allow. If you refuse, Google ' +
          'may only show limited ads, without advertising cookies. You can change your choice ' +
          'at any time from the “Privacy and cookie settings” link at the bottom of the page.',
        'For ads, Google processes data as an independent controller under its own privacy ' +
          'policy; data may go to the United States with the safeguards the GDPR requires. How ' +
          'Google uses data from sites that use its services: ' +
          'https://policies.google.com/technologies/partner-sites. You can manage Google’s ' +
          'personalized ads at https://adssettings.google.com.',
        'Legal basis: your consent (Art. 6(1)(a) GDPR), which you can withdraw at any time ' +
          'without affecting your use of Cardoscope.',
      ],
    },
    {
      title: 'Visit statistics',
      body: [
        'To know how much the app is used we count visits with Umami, a program installed on our ' +
          'own server: the data goes to no third party. Umami uses no cookies and stores nothing ' +
          'in your browser.',
        'For each page viewed it records: the page (without what you searched for), the site you ' +
          'came from, the type of browser, operating system and device, the screen size, the ' +
          'language and the approximate country and area, derived from the IP address. The IP ' +
          'address is not stored: at the moment of the visit it only serves to derive the country ' +
          'and an anonymous code that changes every day, to count visitors without recognizing ' +
          'them. The data cannot identify you and we only look at it in aggregate.',
        'Legal basis: our legitimate interest in understanding how the app is used and improving ' +
          'it (Art. 6(1)(f) GDPR). If your browser asks not to be tracked (“Do Not Track”), the ' +
          'statistics do not start.',
      ],
    },
    {
      title: 'Security and protection from abuse',
      body: [
        'Traffic to the app goes through Cloudflare, which protects the server from attacks and ' +
          'automated traffic: Cloudflare sees your IP address and the technical data of the ' +
          'requests, and processes them on our behalf only for this purpose.',
        'When you ask for a sign-in code, Cloudflare Turnstile checks that a person is asking, ' +
          'not an automated program. The check uses technical signals from the browser and ' +
          'usually asks you nothing; it is not used for advertising.',
        'Legal basis: our legitimate interest in protecting the service and its users ' +
          '(Art. 6(1)(f) GDPR).',
      ],
    },
    {
      title: 'Who handles the data for us',
      body: [
        'We use these providers, who process data on our behalf and only for this purpose:',
        [
          'Contabo GmbH (Germany): the server running the app and the database, in a data ' +
            'center in Germany;',
          'Sendinblue SAS – Brevo (France): sending the e-mails with the sign-in code; it ' +
            'receives your e-mail address and the message;',
          'Cloudflare, Inc. (United States): protecting the website and the Turnstile robot ' +
            'check (see “Security and protection from abuse”).',
        ],
        'For Cardoscope Business, the platforms a shop chooses to connect (eBay, Cardmarket, ' +
          'CardTrader, Instagram, Facebook, Discord, Twitch, YouTube and the shop’s management ' +
          'software) receive the data needed to sell, ship or publish and process it as ' +
          'independent controllers, under their own policies.',
        'Card pictures are loaded by your browser directly from the independent catalogs they ' +
          'come from: TCGdex (https://tcgdex.dev) for Pokémon and Scryfall (https://scryfall.com) ' +
          'for Magic: The Gathering. Like any website, they receive your IP address and your ' +
          'browser’s technical data. The “Open on Cardmarket” buttons take you to Cardmarket’s ' +
          'website, which has its own privacy policy.',
        'The server and the database are in the European Union. Cloudflare is a US company: ' +
          'the data it processes may go to the United States, with the safeguards the GDPR ' +
          'requires (EU-U.S. Data Privacy Framework and standard contractual clauses). We never ' +
          'sell or hand over your data.',
      ],
    },
    {
      title: 'For how long',
      body: [
        [
          'account and online collection: until you delete the account;',
          'profile, photo, badges and wishlist: until you change them or delete the account;',
          'sign-in codes, with the IP address: deleted automatically about 24 hours after they ' +
            'expire (a code works for 15 minutes);',
          'sessions: 90 days, or until you sign out;',
          'listings: visible for 30 days (renewable); once expired, sold, removed or hidden, they ' +
            'are deleted 30 days later with their reports;',
          'database backups: 14 days on the server and 30 days in a copy kept by the controller on ' +
            'their own computer in Italy; data you delete also leaves the backups within 30 days;',
          'scan photos: not kept;',
          'Cardoscope Business, Team data: only the current month. At the start of each month the ' +
            'previous months are deleted; if the 1st is a Sunday or a national holiday, at 7 pm of ' +
            'the next working day. First, the summary of presence, overtime and bonuses goes to the ' +
            'shop’s archive, where it stays 5 years (like the Italian employment register, libro ' +
            'unico del lavoro). When someone leaves the shop, their summary goes to the archive at ' +
            'once and their Team data are deleted;',
          'Business, imported inventory files: the file’s content is deleted 30 days after the ' +
            'import (the quantities that came into stock stay); a preview never imported after 7 ' +
            'days;',
          'Business, the shop’s archive: files stay as long as the shop keeps them, and cannot be ' +
            'removed before the keeping date the shop sets; stock backups: the last 12, or as many as ' +
            'the shop chooses; stock snapshots: the last 10;',
          'Business, all the shop’s data: as long as the shop exists. The owner can download a full ' +
            'backup at any time from the Archive; if they delete their account, the shop and all its ' +
            'data are deleted at once, and from the backups within 30 days.',
        ],
        'The server’s technical logs record errors and faults only, not individual visits, and ' +
          'are overwritten automatically.',
      ],
    },
    {
      title: 'Your rights',
      body: [
        'You can ask at any time to access, correct or delete your data, restrict its use, ' +
          'receive it in a readable format (portability) and object to processing based on ' +
          'legitimate interest.',
        'In the app you can already export the collection as CSV and delete the account with ' +
          'all its data (Collection page → “Delete account”). For anything else write to ' +
          `${CONTACT_EMAIL}: we answer within one month.`,
        'A shop owner can download all of the shop’s data at any time (Archive → Backup). For ' +
          'the data a shop processes about you (if you work there or are its customer) contact ' +
          'the shop.',
        'You may also complain to the Italian data protection authority, the Garante per la ' +
          'protezione dei dati personali (https://www.garanteprivacy.it), or the one where you ' +
          'live.',
      ],
    },
    {
      title: 'Children',
      body: [
        'You must be at least 14 to create an account. Younger people can use the app without ' +
          'an account. If we find an account of someone younger, we delete it.',
      ],
    },
    {
      title: 'Condition estimate',
      body: [
        'The card’s condition is estimated automatically from the photos and is only ' +
          'indicative: it has no legal effect and is not a decision about you.',
      ],
    },
    {
      title: 'Changes',
      body: [
        'If this policy changes we update the date at the top; for important changes we tell ' +
          'you in the app and, if you have an account, by e-mail.',
      ],
    },
  ],
}

const termsIt: LegalDoc = {
  title: 'Termini d’uso',
  updated: UPDATED.it,
  intro:
    'Questi termini regolano l’uso di Cardoscope (app.cardoscope.app). Usando l’app li ' +
    'accetti; se crei un account, li accetti espressamente.',
  sections: [
    {
      title: 'Il servizio',
      body: [
        'Cardoscope è un progetto indipendente di Andrea Negretti (Gallarate, VA, Italia). ' +
          'Riconosce le carte Pokémon da una foto, mostra i prezzi del listino Cardmarket, ' +
          'stima le condizioni della carta, permette di tenere una collezione e di segnalare le ' +
          'carte che metti in vendita su Subito.it, Vinted o Cardmarket.',
        'L’app è gratuita. Cardoscope Business, il servizio per i negozi, ha un piano gratuito ' +
          '(Free) e uno a pagamento (Pro): vedi “Cardoscope Business”.',
        'Il servizio è in fase di prova (beta): può cambiare, avere interruzioni o essere ' +
          'sospeso, anche senza preavviso.',
      ],
    },
    {
      title: 'Prezzi',
      body: [
        'I prezzi provengono dai listini pubblici di Cardmarket (https://www.cardmarket.com), ' +
          'controllati più volte al giorno. Sono solo informativi: possono essere in ritardo, ' +
          'incompleti o diversi dal prezzo a cui una carta si vende davvero, che dipende anche ' +
          'da condizioni, lingua e venditore. Non sono un consiglio di acquisto, vendita o ' +
          'investimento.',
        'Cardoscope non è affiliato a Cardmarket.',
      ],
    },
    {
      title: 'Riconoscimento e stima delle condizioni',
      body: [
        'Il riconoscimento della carta può sbagliare: controlla sempre che la carta mostrata ' +
          'sia la tua.',
        'La stima delle condizioni è automatica, basata sulle foto e solo indicativa. Non è ' +
          'una valutazione professionale (come PSA, BGS o CGC) e non garantisce la condizione ' +
          'che un acquirente o Cardmarket riconoscerebbero.',
      ],
    },
    {
      title: 'Account',
      body: [
        [
          'per creare un account devi avere almeno 14 anni;',
          'l’accesso avviene con un codice mandato alla tua email: proteggi l’accesso alla tua ' +
            'casella;',
          'i dati della collezione li inserisci tu e restano tuoi: puoi esportarli ed ' +
            'eliminarli in ogni momento;',
          'puoi eliminare l’account quando vuoi dalla pagina Collezione.',
        ],
      ],
    },
    {
      title: 'Annunci di vendita',
      body: [
        'Con un account puoi segnalare su Cardoscope una carta della tua collezione che hai messo ' +
          'in vendita su Subito.it, Vinted o Cardmarket, incollando il link dell’annuncio. Cardoscope mostra ' +
          'solo il link e i dati che inserisci: non vende, non incassa e non partecipa in alcun ' +
          'modo alla compravendita, che avviene tra te e l’acquirente sul sito dell’annuncio e ' +
          'secondo le sue regole.',
        'Pubblicando un annuncio dichiari che:',
        [
          'la carta è tua ed è davvero in vendita in quell’annuncio;',
          'il prezzo e la condizione che indichi sono quelli dell’annuncio;',
          'l’annuncio rispetta la legge e le regole di Subito.it, Vinted o Cardmarket.',
        ],
        'Quando la carta è venduta o non è più in vendita, segna l’annuncio come venduto o ' +
          'rimuovilo. Gli annunci scadono dopo 30 giorni se non li rinnovi.',
        'Chiunque abbia un account può segnalare un annuncio con il pulsante “Segnala”; per ' +
          `contenuti illegali puoi anche scrivere a ${CONTACT_EMAIL}, indicando l’annuncio e il ` +
          'motivo. Un annuncio segnalato da più utenti viene nascosto in attesa di verifica. ' +
          'Possiamo rimuovere annunci che violano questi termini e, in caso di abusi ripetuti, ' +
          'sospendere l’account; se un tuo annuncio viene nascosto o rimosso, puoi chiederci il ' +
          'motivo e contestare la decisione allo stesso indirizzo.',
        'Cardoscope non verifica e non garantisce in alcun modo gli annunci collegati: la loro ' +
          'veridicità, l’esattezza di prezzo, condizione e descrizione, la disponibilità della ' +
          'carta, la sua autenticità, né l’identità e l’affidabilità di chi vende. Il contenuto ' +
          'di ogni annuncio è responsabilità esclusiva di chi lo pubblica, e la compravendita ' +
          'resta un accordo tra venditore e acquirente, regolato dal sito dell’annuncio.',
        'Chi compra: prima di pagare controlla l’annuncio e il venditore sul sito esterno e usa ' +
          'solo i pagamenti protetti di Subito.it, Vinted o Cardmarket.',
      ],
    },
    {
      title: 'Cardoscope Business',
      id: 'business',
      body: [
        'Cardoscope Business è riservato a chi agisce per un’attività d’impresa o professionale ' +
          '(negozi, professionisti con partita IVA). Chi apre un negozio dichiara di poter ' +
          'vincolare l’attività che rappresenta e accetta questi termini, compreso l’accordo sul ' +
          'trattamento dei dati qui sotto. Per Business non si applicano le tutele dei consumatori.',
        'Piani. Il piano Free comprende magazzino, vendite, ordini, archivio e Help; il piano Pro ' +
          'aggiunge i collegamenti al gestionale e alle piattaforme di vendita, la pubblicazione ' +
          'sui social, l’import dell’inventario, i backup automatici e più persone nello staff. ' +
          'Prezzo e durata del Pro sono quelli mostrati al momento dell’acquisto. Se il Pro scade, ' +
          'il negozio torna Free: i dati restano, le funzioni Pro si fermano.',
        'Che cosa spetta al negozio. Il negozio risponde dei dati che inserisce e dei ' +
          'collegamenti che attiva. In particolare:',
        [
          'avere titolo per trattare i dati di staff, clienti e venditori che inserisce;',
          'informare lo staff prima di usare il Team, con un’informativa ai sensi dell’art. 13 GDPR ' +
          'e dell’art. 4, comma 3, della legge 300/1970 (si può archiviare e far confermare ' +
          'dall’Archivio);',
          'usare i dati del Team solo per organizzare il lavoro e, se vuole, per premi e ' +
          'riconoscimenti allo staff, con criteri comunicati prima; mai per contestazioni, ' +
          'sanzioni disciplinari, valutazioni negative o licenziamenti, né per controlli che la ' +
          'legge vieta (artt. 4 e 7 della legge 300/1970). Un premio non ottenuto non è una ' +
          'sanzione;',
          'rispettare le regole delle piattaforme che collega;',
          'non inserire categorie particolari di dati (art. 9 GDPR), che il servizio non chiede.',
        ],
        'Staff. Il titolare invita le persone dello staff e può toglierle. Chi lascia il negozio ' +
          'perde l’accesso all’area Lavoro; i suoi dati del Team sono cancellati, dopo averne messo ' +
          'il riepilogo nell’archivio del negozio.',
        'Dati del negozio. I dati restano del negozio: il titolare può scaricarne un backup ' +
          'completo quando vuole, dall’Archivio. Se elimina il suo account, il negozio e tutti i ' +
          'suoi dati sono cancellati subito: conviene scaricare prima un backup.',
        'Strumenti, non decisioni. Cardoscope Business mette a disposizione degli strumenti. Il ' +
          'nostro impegno è farli funzionare sul server e garantire le prestazioni dell’app ' +
          'descritte in questi termini, oltre agli obblighi di responsabile del trattamento ' +
          'dell’accordo qui sotto. Come il negozio usa gli strumenti e i dati, e le decisioni che ' +
          'ne prende (premi e gestione dello staff, prezzi, acquisti e vendite, rapporti con ' +
          'clienti, venditori e piattaforme), restano di sua esclusiva responsabilità. Il negozio ' +
          'tiene indenne Cardoscope dalle pretese di terzi (staff, clienti, autorità) che nascono ' +
          'da un suo uso degli strumenti contrario a questi termini o alla legge.',
        'Responsabilità per Business. Nei limiti consentiti dalla legge, verso il negozio ' +
          'rispondiamo per dolo o colpa grave e, negli altri casi, fino a quanto il negozio ha ' +
          'pagato per Business nei 12 mesi precedenti. Non rispondiamo delle decisioni prese in ' +
          'base a prezzi o numeri mostrati dall’app, né di ciò che fanno le piattaforme collegate.',
        'Approvazione specifica. Le clausole che limitano la nostra responsabilità o ci permettono ' +
          'di sospendere il servizio o di cambiare i termini (“Il servizio”, “Strumenti, non ' +
          'decisioni”, “Responsabilità per Business”, “Modifiche ai termini”), il limite all’uso ' +
          'dei dati del Team (“Che cosa spetta al negozio”) e quella sul foro (Accordo, punto 14) ' +
          'valgono per il ' +
          'negozio solo se il titolare le approva specificamente, ai sensi degli artt. 1341 e 1342 ' +
          'del codice civile: lo fa nell’app con un codice mandato alla sua email, che vale come ' +
          'firma elettronica semplice. Ne conserviamo la prova: data, ora, indirizzo email e testo ' +
          'delle clausole.',
      ],
    },
    {
      title: 'Accordo sul trattamento dei dati (Business)',
      id: 'dpa',
      body: [
        'Questo accordo (art. 28 GDPR) fa parte dei termini di Cardoscope Business e vale tra il ' +
          'negozio che li accetta, con i dati indicati nel suo Profilo (“Titolare”), e Andrea ' +
          'Negretti, Gallarate (VA), Italia (“Responsabile”), finché il negozio usa Business.',
        [
          '1. Oggetto. Il Responsabile tratta i dati personali che il Titolare inserisce o collega ' +
          'a Cardoscope Business solo per fornire il servizio: magazzino, acquisti e vendite, ' +
          'ordini e spedizioni, collegamenti a piattaforme e gestionale, social, archivio, Team.',
          '2. Interessati e dati. Staff del Titolare (dati del Team), clienti (dati degli ordini), ' +
          'venditori privati (identità e documento), fornitori e contatti nei file caricati, come ' +
          'descritti nell’informativa privacy, sezione “Cardoscope Business”. Il servizio non ' +
          'richiede categorie particolari di dati.',
          '3. Istruzioni. Il Responsabile tratta i dati solo su istruzione documentata del ' +
          'Titolare: questo accordo e l’uso delle funzioni dell’app. Se un’istruzione gli sembra ' +
          'contraria alla legge, lo segnala subito.',
          '4. Riservatezza. Chi accede ai dati per il Responsabile è vincolato alla riservatezza.',
          '5. Sicurezza (art. 32). Connessioni cifrate; credenziali e documenti dei venditori ' +
          'cifrati nel database; nel database ogni negozio vede solo le proprie righe e le aree ' +
          'Personale e Lavoro sono separate; accesso al server solo con chiave; copie di sicurezza ' +
          'giornaliere, tenute 14 giorni sul server e 30 giorni in una seconda copia in Italia; ' +
          'impronta SHA-256 di ogni file dell’archivio. Il Responsabile può migliorare queste ' +
          'misure, non ridurle.',
          '6. Sub-responsabili. Il Titolare autorizza quelli elencati nell’informativa privacy, “A ' +
          'chi affidiamo i dati”. Per aggiungerne o cambiarne uno, il Responsabile avvisa con 30 ' +
          'giorni di anticipo, nell’app e via email; il Titolare può opporsi per motivi fondati e, ' +
          'se non si trova una soluzione, recedere senza penali.',
          '7. Piattaforme collegate. eBay, Cardmarket, CardTrader, i social e il gestionale del ' +
          'Titolare non sono sub-responsabili: il Titolare li collega di sua scelta e ha con loro ' +
          'un rapporto proprio.',
          '8. Diritti degli interessati. Il Responsabile aiuta il Titolare a rispondere (accesso, ' +
          'rettifica, cancellazione, portabilità) con le funzioni dell’app e, se serve, entro 10 ' +
          'giorni dalla richiesta.',
          '9. Violazioni dei dati. Il Responsabile avvisa il Titolare entro 48 ore da quando ne ' +
          'viene a conoscenza, con quello che sa: che cosa è successo, dati e persone coinvolte, ' +
          'misure prese.',
          '10. Valutazione d’impatto. Il Responsabile fornisce le informazioni sul servizio che ' +
          'servono al Titolare per la sua valutazione d’impatto, in particolare per il Team.',
          '11. Conservazione e fine del servizio. I tempi sono quelli dell’informativa privacy, ' +
          '“Per quanto tempo”. Il Titolare può scaricare i propri dati in ogni momento; quando il ' +
          'negozio è cancellato, il Responsabile cancella i dati subito, e dalle copie di sicurezza ' +
          'entro 30 giorni, salvo obblighi di legge.',
          '12. Verifiche. Il Responsabile mette a disposizione le informazioni per dimostrare il ' +
          'rispetto di questo accordo e consente verifiche concordate, con preavviso di 30 giorni.',
          '13. Trasferimenti fuori dall’UE. Server e database sono nell’UE. Cloudflare può trattare ' +
          'dati negli Stati Uniti, con l’EU-U.S. Data Privacy Framework e clausole contrattuali ' +
          'standard.',
          '14. Legge e foro. Legge italiana; per le controversie tra il Titolare e il Responsabile, ' +
          'e per ogni controversia su Cardoscope Business, è competente in via esclusiva il ' +
          'Tribunale di Milano.',
        ],
      ],
    },
    {
      title: 'Uso corretto',
      body: [
        'Non è consentito:',
        [
          'usare l’app per scopi illegali o per danneggiare altri;',
          'scaricare i dati in massa con programmi automatici, o usare l’interfaccia del server ' +
            'fuori dall’app;',
          'aggirare i limiti di sicurezza o accedere ad account altrui;',
          'sovraccaricare il servizio.',
        ],
        'In caso di abuso possiamo sospendere o eliminare l’account, dopo averti avvisato ' +
          'quando possibile.',
      ],
    },
    {
      title: 'Marchi e contenuti',
      body: [
        'Pokémon e i nomi dei personaggi sono marchi di Nintendo, The Pokémon Company, ' +
          'Creatures e GAME FREAK. Magic: The Gathering, i nomi delle carte, i simboli di mana ' +
          'e le illustrazioni sono proprietà di Wizards of the Coast LLC. Cardoscope è un ' +
          'progetto indipendente, non affiliato né approvato da Nintendo, The Pokémon Company, ' +
          'Creatures, GAME FREAK, Wizards of the Coast o Scryfall. I dati e le immagini delle ' +
          'carte provengono da TCGdex (https://tcgdex.dev) per Pokémon e da Scryfall ' +
          '(https://scryfall.com) per Magic, senza modifiche alle immagini; “Cardmarket” è un ' +
          'marchio dei rispettivi proprietari.',
      ],
    },
    {
      title: 'Responsabilità',
      body: [
        'Ci impegniamo a far funzionare bene il servizio, ma non possiamo garantire che sia ' +
          'sempre disponibile, privo di errori o che i dati siano sempre esatti. Nei limiti ' +
          'consentiti dalla legge, non rispondiamo delle decisioni di acquisto o vendita prese ' +
          'in base a prezzi o stime mostrati dall’app, né della perdita della collezione ' +
          'salvata solo nel browser.',
        'Non rispondiamo nemmeno delle compravendite tra utenti, né dei contenuti degli annunci ' +
          'su Subito.it, Vinted o Cardmarket, che sono responsabilità di chi li pubblica.',
        'Restano ferme la responsabilità per dolo o colpa grave e i diritti che la legge ' +
          'riconosce ai consumatori.',
      ],
    },
    {
      title: 'Modifiche ai termini',
      body: [
        'Possiamo aggiornare questi termini: la data in alto indica l’ultima versione. Per i ' +
          'cambiamenti importanti avvisiamo nell’app e, se hai un account, via email.',
      ],
    },
    {
      title: 'Legge applicabile e contatti',
      body: [
        'Si applica la legge italiana. Se sei un consumatore, è competente il giudice del ' +
          'luogo in cui risiedi.',
        `Per qualsiasi domanda: ${CONTACT_EMAIL}.`,
      ],
    },
  ],
}

const termsEn: LegalDoc = {
  title: 'Terms of use',
  updated: UPDATED.en,
  intro:
    'These terms govern the use of Cardoscope (app.cardoscope.app). By using the app you ' +
    'accept them; by creating an account you accept them expressly. The Italian version ' +
    'prevails.',
  sections: [
    {
      title: 'The service',
      body: [
        'Cardoscope is an independent project by Andrea Negretti (Gallarate, VA, Italy). It ' +
          'recognizes Pokémon cards from a photo, shows Cardmarket price guide prices, ' +
          'estimates the card’s condition, lets you keep a collection and show the cards you put up ' +
          'for sale on Subito.it, Vinted or Cardmarket.',
        'The app is free. Cardoscope Business, the service for shops, has a free plan (Free) and ' +
          'a paid one (Pro): see “Cardoscope Business”.',
        'The service is in a trial phase (beta): it may change, have interruptions or be ' +
          'suspended, even without notice.',
      ],
    },
    {
      title: 'Prices',
      body: [
        'Prices come from Cardmarket’s public price guides (https://www.cardmarket.com), ' +
          'checked several times a day. They are for information only: they may be late, ' +
          'incomplete or different from what a card really sells for, which also depends on ' +
          'condition, language and seller. They are not advice to buy, sell or invest.',
        'Cardoscope is not affiliated with Cardmarket.',
      ],
    },
    {
      title: 'Recognition and condition estimate',
      body: [
        'Card recognition can be wrong: always check that the card shown is yours.',
        'The condition estimate is automatic, based on the photos and only indicative. It is ' +
          'not a professional grade (like PSA, BGS or CGC) and does not guarantee the condition ' +
          'a buyer or Cardmarket would recognize.',
      ],
    },
    {
      title: 'Account',
      body: [
        [
          'you must be at least 14 to create an account;',
          'you sign in with a code sent to your e-mail: keep your mailbox secure;',
          'you enter the collection data yourself and it stays yours: you can export and ' +
            'delete it at any time;',
          'you can delete the account whenever you want from the Collection page.',
        ],
      ],
    },
    {
      title: 'Listings',
      body: [
        'With an account you can show on Cardoscope a card of your collection that you put up for ' +
          'sale on Subito.it, Vinted or Cardmarket, by pasting the listing’s link. Cardoscope only shows the ' +
          'link and the details you enter: it does not sell, collect payments or take any part in ' +
          'the sale, which happens between you and the buyer on the listing’s site, under its rules.',
        'By publishing a listing you declare that:',
        [
          'the card is yours and really for sale in that listing;',
          'the price and condition you give are those of the listing;',
          'the listing complies with the law and with the rules of Subito.it, Vinted or Cardmarket.',
        ],
        'When the card is sold or no longer for sale, mark the listing as sold or remove it. ' +
          'Listings expire after 30 days unless you renew them.',
        'Anyone with an account can report a listing with the “Report” button; for illegal ' +
          `content you can also write to ${CONTACT_EMAIL}, naming the listing and the reason. A ` +
          'listing reported by several users is hidden until checked. We may remove listings ' +
          'that break these terms and, for repeated abuse, suspend the account; if your listing ' +
          'is hidden or removed, you can ask us why and contest the decision at the same address.',
        'Cardoscope does not check or guarantee the linked listings in any way: neither their ' +
          'truthfulness, the accuracy of price, condition and description, the availability or ' +
          'authenticity of the card, nor the identity and reliability of the seller. Each ' +
          'listing’s content is the sole responsibility of whoever publishes it, and the sale ' +
          'remains an agreement between seller and buyer, governed by the listing’s site.',
        'Buyers: before paying, check the listing and the seller on the other site and only use ' +
          'the protected payments of Subito.it, Vinted or Cardmarket.',
      ],
    },
    {
      title: 'Cardoscope Business',
      id: 'business',
      body: [
        'Cardoscope Business is for those acting for a business or profession (shops, ' +
          'professionals with a VAT number). Whoever opens a shop declares they can bind the ' +
          'business they represent and accepts these terms, including the data processing agreement ' +
          'below. Consumer protections do not apply to Business.',
        'Plans. The Free plan includes stock, sales, orders, archive and Help; the Pro plan adds ' +
          'the connections to management software and sales platforms, social publishing, inventory ' +
          'import, automatic backups and more staff. The price and length of Pro are those shown at ' +
          'purchase. If Pro ends, the shop goes back to Free: the data stay, the Pro features stop.',
        'What is up to the shop. The shop is responsible for the data it enters and the ' +
          'connections it turns on. In particular:',
        [
          'having a legal basis for the data of staff, customers and sellers it enters;',
          'informing its staff before using the Team, with a notice under Art. 13 GDPR and Art. ' +
          '4(3) of Italian law 300/1970 (it can be archived and confirmed from the Archive);',
          'using Team data only to organize work and, if it wishes, for rewards and recognition ' +
          'to staff, with criteria shared beforehand; never for disciplinary charges, sanctions, ' +
          'negative appraisals or dismissals, nor for monitoring the law forbids (Articles 4 and 7 ' +
          'of law 300/1970). A reward not obtained is not a sanction;',
          'following the rules of the platforms it connects;',
          'not entering special categories of data (Art. 9 GDPR), which the service does not ask ' +
          'for.',
        ],
        'Staff. The owner invites staff members and can remove them. Whoever leaves the shop ' +
          'loses access to the Work area; their Team data are deleted after their summary goes to ' +
          'the shop’s archive.',
        'The shop’s data. The data belong to the shop: the owner can download a full backup ' +
          'whenever they want, from the Archive. If they delete their account, the shop and all its ' +
          'data are deleted at once: download a backup first.',
        'Tools, not decisions. Cardoscope Business provides tools. Our commitment is to run them ' +
          'on the server and deliver the app’s performance described in these terms, plus the ' +
          'processor’s obligations in the agreement below. How the shop uses the tools and the ' +
          'data, and the decisions it takes with them (rewards and staff management, prices, ' +
          'purchases and sales, dealings with customers, sellers and platforms), remain its sole ' +
          'responsibility. The shop holds Cardoscope harmless from third-party claims (staff, ' +
          'customers, authorities) arising from its use of the tools against these terms or the ' +
          'law.',
        'Liability for Business. As far as the law allows, towards the shop we are liable for ' +
          'wilful misconduct or gross negligence and, in other cases, up to what the shop paid for ' +
          'Business in the previous 12 months. We are not liable for decisions based on prices or ' +
          'figures shown by the app, nor for what connected platforms do.',
        'Specific approval. The clauses that limit our liability or let us suspend the service or ' +
          'change the terms (“The service”, “Tools, not decisions”, “Liability for Business”, ' +
          '“Changes to the terms”), the limit on using Team data (“What is up to the shop”) and ' +
          'the one on the court (Agreement, point 14) bind the shop only if its owner approves them ' +
          'specifically, under Articles 1341 and 1342 of the Italian civil code: they do it in the ' +
          'app with a code sent to their e-mail, which counts as a simple electronic signature. We ' +
          'keep the proof: date, time, e-mail address and the clauses’ text.',
      ],
    },
    {
      title: 'Data processing agreement (Business)',
      id: 'dpa',
      body: [
        'This agreement (Art. 28 GDPR) is part of the Cardoscope Business terms and binds the ' +
          'shop that accepts them, with the details in its Profile (“Controller”), and Andrea ' +
          'Negretti, Gallarate (VA), Italy (“Processor”), as long as the shop uses Business.',
        [
          '1. Subject. The Processor processes the personal data the Controller enters or connects ' +
          'to Cardoscope Business only to provide the service: stock, purchases and sales, orders ' +
          'and shipping, connections to platforms and management software, social, archive, Team.',
          '2. Data subjects and data. The Controller’s staff (Team data), customers (order data), ' +
          'private sellers (identity and document), suppliers and contacts in uploaded files, as ' +
          'described in the privacy policy, “Cardoscope Business”. The service needs no special ' +
          'categories of data.',
          '3. Instructions. The Processor processes the data only on the Controller’s documented ' +
          'instructions: this agreement and the use of the app’s features. If an instruction seems ' +
          'unlawful, it says so at once.',
          '4. Confidentiality. Whoever accesses the data for the Processor is bound to ' +
          'confidentiality.',
          '5. Security (Art. 32). Encrypted connections; credentials and sellers’ documents ' +
          'encrypted in the database; in the database each shop sees only its own rows and the ' +
          'Personal and Work areas are kept apart; server access by key only; daily backups, kept ' +
          '14 days on the server and 30 days in a second copy in Italy; a SHA-256 fingerprint of ' +
          'every archive file. The Processor may improve these measures, not reduce them.',
          '6. Sub-processors. The Controller authorizes those listed in the privacy policy, “Who ' +
          'handles the data for us”. To add or change one, the Processor gives 30 days’ notice, in ' +
          'the app and by e-mail; the Controller may object on reasonable grounds and, if no ' +
          'solution is found, withdraw without penalty.',
          '7. Connected platforms. eBay, Cardmarket, CardTrader, the social networks and the ' +
          'Controller’s management software are not sub-processors: the Controller connects them by ' +
          'choice and has its own relationship with them.',
          '8. Data subjects’ rights. The Processor helps the Controller answer (access, ' +
          'rectification, erasure, portability) with the app’s features and, if needed, within 10 ' +
          'days of the request.',
          '9. Data breaches. The Processor informs the Controller within 48 hours of learning of ' +
          'one, with what it knows: what happened, data and people affected, measures taken.',
          '10. Impact assessment. The Processor provides the information about the service the ' +
          'Controller needs for its impact assessment, in particular for the Team.',
          '11. Retention and end of service. Retention is as in the privacy policy, “For how long”. ' +
          'The Controller can download its data at any time; when the shop is deleted, the ' +
          'Processor deletes the data at once, and from backups within 30 days, unless the law ' +
          'requires otherwise.',
          '12. Audits. The Processor makes available the information needed to show compliance with ' +
          'this agreement and allows agreed audits, with 30 days’ notice.',
          '13. Transfers outside the EU. Server and database are in the EU. Cloudflare may process ' +
          'data in the United States, under the EU-U.S. Data Privacy Framework and standard ' +
          'contractual clauses.',
          '14. Law and court. Italian law; the Court of Milan (Tribunale di Milano) has exclusive ' +
          'jurisdiction over disputes between Controller and Processor and over any dispute about ' +
          'Cardoscope Business.',
        ],
      ],
    },
    {
      title: 'Fair use',
      body: [
        'You may not:',
        [
          'use the app for illegal purposes or to harm others;',
          'download data in bulk with automated programs, or use the server’s interface ' +
            'outside the app;',
          'get around security limits or access other people’s accounts;',
          'overload the service.',
        ],
        'In case of abuse we may suspend or delete the account, telling you first where ' +
          'possible.',
      ],
    },
    {
      title: 'Trademarks and content',
      body: [
        'Pokémon and character names are trademarks of Nintendo, The Pokémon Company, ' +
          'Creatures and GAME FREAK. Magic: The Gathering, card names, mana symbols and card ' +
          'art are property of Wizards of the Coast LLC. Cardoscope is an independent project, ' +
          'neither affiliated with nor endorsed by Nintendo, The Pokémon Company, Creatures, ' +
          'GAME FREAK, Wizards of the Coast or Scryfall. Card data and pictures come from ' +
          'TCGdex (https://tcgdex.dev) for Pokémon and Scryfall (https://scryfall.com) for ' +
          'Magic, with pictures unaltered; “Cardmarket” is a trademark of its owners.',
      ],
    },
    {
      title: 'Liability',
      body: [
        'We do our best to keep the service working, but we cannot guarantee that it is always ' +
          'available, free of errors or that the data is always accurate. As far as the law ' +
          'allows, we are not liable for buying or selling decisions based on prices or ' +
          'estimates shown by the app, nor for the loss of a collection saved only in the ' +
          'browser.',
        'Nor are we liable for sales between users or for the content of listings on Subito.it or ' +
          'Vinted, which is the responsibility of whoever publishes them.',
        'This does not limit liability for wilful misconduct or gross negligence, nor the ' +
          'rights the law gives consumers.',
      ],
    },
    {
      title: 'Changes to the terms',
      body: [
        'We may update these terms: the date at the top shows the latest version. For ' +
          'important changes we tell you in the app and, if you have an account, by e-mail.',
      ],
    },
    {
      title: 'Applicable law and contact',
      body: [
        'Italian law applies. If you are a consumer, the courts where you live have ' +
          'jurisdiction.',
        `For any question: ${CONTACT_EMAIL}.`,
      ],
    },
  ],
}

export const LEGAL: Record<'privacy' | 'terms', Record<Lang, LegalDoc>> = {
  privacy: { it: privacyIt, en: privacyEn },
  terms: { it: termsIt, en: termsEn },
}
