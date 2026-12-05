// Privacy policy and terms of use, in both languages. A paragraph is a string,
// a bulleted list an array of strings. Web addresses become links by themselves.
// When the text changes, change UPDATED too.
import type { Lang } from './api/client'

export const CONTACT_EMAIL = 'andrea.negrez@gmail.com'
const UPDATED = { it: '4 dicembre 2026', en: '4 December 2026' }

export type LegalSection = { title: string; body: (string | string[])[] }
export type LegalDoc = { title: string; updated: string; intro: string; sections: LegalSection[] }

const privacyIt: LegalDoc = {
  title: 'Informativa sulla privacy',
  updated: UPDATED.it,
  intro:
    'Questa informativa spiega quali dati personali tratta Cardoscope (l’app su ' +
    'app.cardoscope.app e il sito cardoscope.app), perché, per quanto tempo e quali sono i ' +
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
        'Le immagini delle carte vengono caricate dal tuo browser direttamente da TCGdex ' +
          '(https://tcgdex.dev), un catalogo indipendente: come ogni sito, TCGdex riceve il ' +
          'tuo indirizzo IP e i dati tecnici del browser. I pulsanti “Apri su Cardmarket” ' +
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
          'codici di accesso, con l’indirizzo IP: cancellati automaticamente circa 24 ore dopo ' +
            'la scadenza (il codice vale 15 minuti);',
          'sessioni: 90 giorni, o fino a quando esci;',
          'annunci: visibili 30 giorni (rinnovabili); quando scadono, vengono venduti, rimossi o ' +
            'nascosti, sono cancellati dopo altri 30 giorni insieme alle loro segnalazioni;',
          'copie di sicurezza del database: 14 giorni sul server e 30 giorni in una copia che il ' +
            'titolare conserva su un proprio computer in Italia; i dati che elimini spariscono ' +
            'anche dalle copie entro 30 giorni;',
          'foto delle scansioni: non conservate.',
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
    'This policy explains which personal data Cardoscope (the app at app.cardoscope.app and ' +
    'the website cardoscope.app) processes, why, for how long, and ' +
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
        'Card pictures are loaded by your browser directly from TCGdex (https://tcgdex.dev), an ' +
          'independent catalog: like any website, TCGdex receives your IP address and your ' +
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
          'sign-in codes, with the IP address: deleted automatically about 24 hours after they ' +
            'expire (a code works for 15 minutes);',
          'sessions: 90 days, or until you sign out;',
          'listings: visible for 30 days (renewable); once expired, sold, removed or hidden, they ' +
            'are deleted 30 days later with their reports;',
          'database backups: 14 days on the server and 30 days in a copy kept by the controller on ' +
            'their own computer in Italy; data you delete also leaves the backups within 30 days;',
          'scan photos: not kept.',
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
        'Il servizio è gratuito e in fase di prova (beta): può cambiare, avere interruzioni ' +
          'o essere sospeso, anche senza preavviso.',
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
          'Creatures e GAME FREAK. Cardoscope è un progetto indipendente, non affiliato né ' +
          'approvato da loro. I dati e le immagini delle carte provengono da TCGdex ' +
          '(https://tcgdex.dev); “Cardmarket” è un marchio dei rispettivi proprietari.',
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
        'The service is free and in a trial phase (beta): it may change, have interruptions or ' +
          'be suspended, even without notice.',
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
          'Creatures and GAME FREAK. Cardoscope is an independent project, neither affiliated ' +
          'with nor endorsed by them. Card data and pictures come from TCGdex ' +
          '(https://tcgdex.dev); “Cardmarket” is a trademark of its owners.',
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
