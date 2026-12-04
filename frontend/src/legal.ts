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
    'Questa informativa spiega quali dati personali tratta Cardoscope, perché, per quanto ' +
    'tempo e quali sono i tuoi diritti, secondo il Regolamento UE 2016/679 (GDPR).',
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
      title: 'Cookie e archiviazione nel browser',
      body: [
        'Cardoscope usa solo strumenti tecnici, necessari al funzionamento, per cui non serve ' +
          'il consenso:',
        [
          'il cookie “cs_session”, solo se accedi con un account: tiene aperta la sessione ' +
            'per 90 giorni o finché non esci;',
          'l’archiviazione locale del browser, per ricordare la lingua scelta e la collezione ' +
            'sul dispositivo.',
        ],
        'Non usiamo cookie di profilazione, strumenti di statistica o pubblicità.',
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
            'riceve il tuo indirizzo email e il testo del messaggio.',
        ],
        'Le immagini delle carte vengono caricate dal tuo browser direttamente da TCGdex ' +
          '(https://tcgdex.dev), un catalogo indipendente: come ogni sito, TCGdex riceve il ' +
          'tuo indirizzo IP e i dati tecnici del browser. I pulsanti “Apri su Cardmarket” ' +
          'portano al sito di Cardmarket, che ha una sua informativa.',
        'I dati restano nell’Unione europea. Non vendiamo né cediamo i tuoi dati a nessuno.',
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
          'copie di sicurezza del database: 14 giorni; i dati che elimini spariscono anche ' +
            'dalle copie entro questo tempo;',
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
    'This policy explains which personal data Cardoscope processes, why, for how long, and ' +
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
      title: 'Cookies and browser storage',
      body: [
        'Cardoscope only uses technical tools needed for it to work, which need no consent:',
        [
          'the “cs_session” cookie, only if you sign in: it keeps you signed in for 90 days or ' +
            'until you sign out;',
          'the browser’s local storage, to remember your language and the collection on the ' +
            'device.',
        ],
        'We use no profiling cookies, analytics or advertising.',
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
            'receives your e-mail address and the message.',
        ],
        'Card pictures are loaded by your browser directly from TCGdex (https://tcgdex.dev), an ' +
          'independent catalog: like any website, TCGdex receives your IP address and your ' +
          'browser’s technical data. The “Open on Cardmarket” buttons take you to Cardmarket’s ' +
          'website, which has its own privacy policy.',
        'The data stays in the European Union. We never sell or hand over your data.',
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
          'database backups: 14 days; data you delete also leaves the backups within that time;',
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
          'stima le condizioni della carta e permette di tenere una collezione.',
        'Il servizio è gratuito e in fase di prova (beta): può cambiare, avere interruzioni ' +
          'o essere sospeso, anche senza preavviso.',
      ],
    },
    {
      title: 'Prezzi',
      body: [
        'I prezzi provengono dai listini pubblici di Cardmarket (https://www.cardmarket.com), ' +
          'aggiornati ogni giorno. Sono solo informativi: possono essere in ritardo, ' +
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
          'estimates the card’s condition and lets you keep a collection.',
        'The service is free and in a trial phase (beta): it may change, have interruptions or ' +
          'be suspended, even without notice.',
      ],
    },
    {
      title: 'Prices',
      body: [
        'Prices come from Cardmarket’s public price guides (https://www.cardmarket.com), ' +
          'updated daily. They are for information only: they may be late, ' +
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
