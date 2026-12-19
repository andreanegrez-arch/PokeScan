// The app's text in Italian and English. The language also picks the card
// names and the condition notes the API sends back.
import { createContext, useContext } from 'react'
import type { Condition, Lang } from './api/client'

const it = {
  locale: 'it-IT',
  tagline: 'Riconosce le carte Pokémon dal codice stampato e mostra il prezzo su Cardmarket.',
  navScan: 'Scansiona',
  navSearch: 'Cerca',
  language: 'Lingua',
  credits:
    'Dati delle carte: TCGdex (Pokémon), Scryfall (Magic) · Prezzi: listino Cardmarket, ' +
    'controllato più volte al giorno',
  disclaimer:
    'Progetto indipendente, non affiliato né approvato da Nintendo, The Pokémon Company, ' +
    'Creatures, GAME FREAK, Wizards of the Coast o Scryfall. Pokémon, Magic: The Gathering ' +
    'e i nomi delle carte e dei personaggi sono marchi dei rispettivi proprietari.',
  loading: 'Caricamento…',
  error: (message: string) => `Errore: ${message}`,
  serverDown: 'Il server non risponde. Il backend è avviato?',
  pageNotFound: 'Questa pagina non esiste.',
  siteDescription:
    'Scansiona una carta Pokémon: riconoscimento, prezzi Cardmarket con storico e una stima delle condizioni.',
  cardDescription: (name: string, set: string, number: string) =>
    `${name} (${set} ${number}): prezzo Cardmarket, andamento nel tempo e stima delle condizioni con una foto.`,
  goHome: 'Torna alla scansione',

  quickTitle: 'Scansione in serie',
  quickIntro:
    'Passa le carte una dopo l’altra davanti alla fotocamera: ognuna viene riconosciuta ' +
    'da sola e finisce nell’elenco. Solo il fronte, senza stima delle condizioni.',
  modesLabel: 'Tipo di scansione',
  modeSingle: 'Scansione singola',
  modeSingleText: 'Una carta, fronte e retro, con stima delle condizioni',
  modeQuick: 'Scansione in serie',
  modeQuickText: 'Tante carte di fila, solo il fronte',
  quickTip1: 'Tieni il telefono a 20–30 cm dalla carta, su uno sfondo scuro e uniforme.',
  quickTip2:
    'Metti la carta dentro la cornice, tutta intera, e tienila ferma un attimo: la foto ' +
    'parte da sola. Se non parte, tocca l’immagine o «Scatta ora». Poi cambia carta.',
  quickTip3: 'Evita i riflessi: niente luce diretta sulla carta, toglila dalla bustina se puoi.',
  quickStart: 'Avvia la fotocamera',
  quickResume: 'Continua a scansionare',
  quickStop: 'Fine',
  quickTakeNow: 'Scatta ora',
  quickTapHint: 'Puoi anche toccare l’immagine per scattare subito.',
  quickHold: 'Tieni ferma la carta nella cornice…',
  quickNext: 'Fatto. Passa alla carta successiva.',
  quickWait: (n: number) => `Sto leggendo ${n === 1 ? 'una carta' : `${n} carte`}, un attimo…`,
  quickMissed:
    'Non ho trovato una carta da leggere. Avvicinala, raddrizzala o evita i riflessi, poi ' +
    'muovila di poco.',
  quickPending: 'Lettura in corso…',
  quickCount: (n: number) => (n === 1 ? '1 carta' : `${n} carte`),
  quickValue: 'valore',
  quickReading: (n: number) => `${n} in lettura`,
  quickAddAll: 'Aggiungi alla collezione',
  quickAdded: (n: number) =>
    n === 1 ? '1 carta aggiunta alla collezione.' : `${n} carte aggiunte alla collezione.`,
  quickClear: 'Svuota',
  quickClearConfirm: 'Svuotare l’elenco della scansione in serie?',
  quickRemove: 'Togli',
  quickLess: 'Una copia in meno',
  quickMore: 'Una copia in più',
  quickNote:
    'Valore: trend Cardmarket della versione normale. Le carte vengono aggiunte come versione ' +
    'normale e senza condizione: puoi cambiarle dalla collezione.',
  quickNoneYet: 'Nessuna carta riconosciuta finora.',
  quickFull: (n: number) => `Hai raggiunto le ${n} foto di questa sessione. Svuota l’elenco per ricominciare.`,

  scanTitle: 'Scansiona una carta',
  scanIntro:
    'Fotografa il fronte: la carta viene riconosciuta dal codice stampato in basso. ' +
    'Aggiungi il retro per una stima delle condizioni.',
  front: 'Fronte',
  frontHint: 'Obbligatorio',
  backSide: 'Retro',
  backHint: 'Facoltativo, per le condizioni',
  takePhoto: 'Scatta foto',
  uploadPhoto: 'Carica foto',
  fromGallery: 'Dalla galleria',
  dropHere: 'oppure trascina qui un’immagine',
  removePhoto: 'Rimuovi',
  cameraTitle: (side: string) => `Scatta la foto: ${side.toLowerCase()}`,
  cameraStarting: 'Avvio della fotocamera…',
  cameraHint:
    'Tieni la carta dentro la cornice, a 20–30 cm dalla fotocamera, su uno sfondo scuro.',
  checkPhoto: 'Controlla che il codice in basso sulla carta si legga bene.',
  capture: 'Scatta',
  usePhoto: 'Usa questa foto',
  retake: 'Riprova',
  switchCamera: 'Cambia fotocamera',
  cancel: 'Annulla',
  cameraDenied:
    'Il browser non ha il permesso di usare la fotocamera. Consentilo dall’icona accanto ' +
    'all’indirizzo, oppure carica una foto.',
  cameraMissing: 'Nessuna fotocamera trovata. Carica una foto.',
  cameraBusy: 'La fotocamera è già usata da un’altra applicazione.',
  cameraFailed: (message: string) => `Non riesco ad avviare la fotocamera: ${message}`,
  photoOf: (side: string) => `Foto: ${side}`,
  photoTips:
    'Inquadra tutta la carta, su un piano scuro e opaco, con luce uniforme e senza riflessi.',
  scan: 'Scansiona',
  scanning: 'Scansione in corso…',
  scanSteps: [
    'Cerco la carta nella foto…',
    'La raddrizzo…',
    'Leggo il codice in basso…',
    'Cerco nel catalogo…',
    'Misuro i bordi…',
  ],
  caught: 'Trovata!',
  matched: 'Carta riconosciuta:',
  ambiguous: (code: string) => `Il codice ${code} corrisponde a più carte. Qual è la tua?`,
  unreadable:
    'Non riesco a leggere il codice in basso sulla carta. Riprova con una foto più nitida ' +
    'e ben illuminata, oppure cerca la carta a mano.',
  notFound: (code: string) => `Il codice ${code} non corrisponde a nessuna carta del catalogo.`,
  otherSets:
    'Il catalogo ha le espansioni internazionali (inglese, italiano e le altre lingue ' +
    'europee). Le carte giapponesi, cinesi e coreane hanno espansioni proprie e non ci sono.',
  searchByHand: 'Cerca a mano',
  scanGameLabel: 'Gioco della carta',
  scanGameNames: { pokemon: 'Pokémon', magic: 'Magic' } as Record<string, string>,
  scanMagicNote:
    'Magic: troviamo la carta dal codice in basso a sinistra (sigla del set e numero) o, sulle carte più vecchie, dal nome. La stima delle condizioni per Magic arriverà più avanti.',

  searchTitle: 'Cerca una carta',
  searchLabel: 'Nome o codice della carta',
  searchPlaceholder: 'Pikachu, oppure SVI 025/198',
  searchHint: 'Per nome, oppure con il codice stampato in basso sulla carta.',
  searchGame: 'Gioco',
  searchPlaceholderGame: { magic: 'Llanowar Elves, oppure DMU 123' } as Record<string, string>,
  searchHintGame: {
    magic: 'Per nome (in inglese), oppure con la sigla del set e il numero stampati in basso a sinistra.',
  } as Record<string, string>,
  foil: 'Foil',
  printTags: { showcase: 'Showcase', extendedart: 'Extended art', borderless: 'Senza bordo', fullart: 'Full art', retro: 'Cornice retrò', etched: 'Etched foil', inverted: 'Inverted', prerelease: 'Prerelease', stamped: 'Timbro promo', promopack: 'Promo pack', serialized: 'Numerata', textured: 'Textured foil', galaxyfoil: 'Galaxy foil', surgefoil: 'Surge foil', doublerainbow: 'Double rainbow', buyabox: 'Buy-a-box', bundle: 'Bundle', boxtopper: 'Box topper', gilded: 'Gilded foil', halofoil: 'Halo foil' } as Record<string, string>,
  quickFoilHint: 'Foil: riconosciuto dalla stellina ★ nel codice (carte dal 2015). Le foil più vecchie non ce l’hanno: toccalo per segnarla.',
  sourceCredit: {
    magic: 'Dati e immagine della carta: Scryfall. Immagine non modificata, come chiede Scryfall.',
  } as Record<string, string>,
  searchedAsCode: (code: string) => `Cercato come codice: ${code}`,
  results: (count: number) => (count === 1 ? '1 carta' : `${count} carte`),
  noResults: 'Nessuna carta trovata.',
  noPrice: 'Prezzo n.d.',
  noImage: 'Immagine non disponibile',
  noImageNote: 'Il catalogo da cui arriva questa carta (TCGdex o Scryfall) non ne ha ancora l’immagine.',

  number: 'n.',
  rarity: 'Rarità',
  category: 'Categoria',
  hp: 'PS',
  types: 'Tipi',
  illustrator: 'Illustratore',
  released: 'Uscita',
  printedAs: 'Versioni',
  categories: { Pokemon: 'Pokémon', Trainer: 'Allenatore', Energy: 'Energia' } as Record<
    string,
    string
  >,
  // The catalog has the energy types in English.
  typeNames: {
    Colorless: 'Incolore',
    Darkness: 'Oscurità',
    Dragon: 'Drago',
    Fairy: 'Folletto',
    Fighting: 'Lotta',
    Fire: 'Fuoco',
    Grass: 'Erba',
    Lightning: 'Lampo',
    Metal: 'Metallo',
    Psychic: 'Psico',
    Water: 'Acqua',
  } as Record<string, string>,
  variants: {
    normal: 'Normale',
    reverse: 'Reverse holo',
    holo: 'Holo',
    firstEdition: 'Prima edizione',
    wPromo: 'Promo W',
  } as Record<string, string>,
  cardNotFound: 'Carta non trovata.',

  prices: 'Prezzi Cardmarket',
  openCardmarket: 'Apri su Cardmarket',
  searchCardmarket: 'Cerca su Cardmarket',
  priceGuideOf: (date: string) => `Listino del ${date}`,
  trend: 'Trend',
  low: 'Minimo',
  avg7: 'Media 7 giorni',
  avg30: 'Media 30 giorni',
  noPrices: 'Questa carta non ha un prezzo su Cardmarket.',
  sharedWith:
    'Lo stesso prodotto Cardmarket è collegato anche a queste carte, quindi i prezzi ' +
    'potrebbero riferirsi a una di loro:',

  history: 'Prezzo trend nel tempo',
  variant: 'Versione',
  period: 'Periodo',
  ranges: { 30: '30 giorni', 90: '3 mesi', 365: '1 anno' } as Record<number, string>,
  noHistory: 'Nessun prezzo trend registrato in questo periodo.',
  onePoint: (price: string, date: string) =>
    `Per ora c'è un solo giorno di prezzi: ${price} il ${date}. ` +
    'Lo storico cresce di un giorno alla volta.',
  chartLabel: (days: number, from: string, to: string, last: string) =>
    `Grafico del prezzo trend: ${days} giorni dal ${from} al ${to}, ultimo prezzo ${last}. ` +
    'Usa le frecce per scorrere i giorni.',
  showTable: 'Mostra i dati in tabella',
  date: 'Data',
  price: 'Prezzo',

  conditionTitle: 'Condizioni dalle tue foto',
  indicative: 'Stima indicativa',
  noEstimate: 'Nessuna stima complessiva',
  frontCentering: 'Centratura fronte',
  backCentering: 'Centratura retro',
  leftRight: 'sinistra-destra',
  topBottom: 'alto-basso',
  borderSides: { left: 'sinistro', right: 'destro', top: 'superiore', bottom: 'inferiore' },
  widerBy: (side: string, mm: string) => `bordo ${side} più largo di ${mm} mm`,
  whitening: 'Sbiancatura dei bordi (retro)',

  navCollection: 'Collezione',
  navHelp: 'Help',
  help: {
    title: 'Help',
    intro: 'Qualcosa non va? Scrivici: leggiamo ogni segnalazione e rispondiamo via email.',
    reportTitle: 'Segnala un problema',
    about: 'Di cosa si tratta',
    categories: {
      scansione: 'Una carta riconosciuta male',
      prezzo: 'Un prezzo sbagliato',
      collezione: 'La collezione o il salvataggio online',
      annunci: 'Un annuncio',
      account: 'L’account',
      altro: 'Altro',
    } as Record<string, string>,
    subject: 'In breve',
    body: 'Cosa è successo',
    bodyPlaceholder: 'Cosa stavi facendo, cosa ti aspettavi, cosa è successo invece.',
    send: 'Invia la segnalazione',
    sent: (number: string) => `Segnalazione ${number} inviata. Ti rispondiamo via email.`,
    tooMany: 'Hai già mandato diverse segnalazioni oggi. Riprova domani o scrivici via email.',
    signedOut: 'Per mandare una segnalazione dall’app accedi con la tua email. Oppure scrivici direttamente:',
    email: 'Scrivi a info@cardoscope.app',
    shopTitle: 'Il tuo negozio',
    shopText: 'Per i clienti del negozio: contestazioni guidate per i casi più comuni e la lista di quelle aperte.',
    openDispute: 'Apri una contestazione',
    disputes: 'Lista contestazioni',
    shopReport: 'Le segnalazioni che mandi da qui arrivano con i dati del tuo negozio.',
    error: 'Non è stato possibile inviare la segnalazione. Riprova.',
  },
  addTitle: 'Nella tua collezione',
  ownedCount: (count: number) =>
    count === 0 ? 'Non ce l’hai ancora.' : count === 1 ? 'Ne hai 1 copia.' : `Ne hai ${count} copie.`,
  seeCollection: 'Vedi la collezione',
  condition: 'Condizione',
  conditionUnknown: 'Non indicata',
  fromScan: 'dalla scansione',
  quantity: 'Quantità',
  purchasePrice: 'Prezzo pagato (€, a copia)',
  optional: 'facoltativo',
  addToCollection: 'Aggiungi alla collezione',
  added: 'Aggiunta alla collezione.',
  collectionTitle: 'La mia collezione',
  collectionLocal:
    'La collezione è salvata solo in questo browser, su questo dispositivo. Esportala ogni ' +
    'tanto: se cancelli i dati del browser, va persa.',
  collectionEmpty: 'La collezione è vuota. Scansiona o cerca una carta e aggiungila dalla sua pagina.',
  copies: (count: number) => (count === 1 ? '1 copia' : `${count} copie`),
  cardsCount: 'Carte',
  marketValue: 'Valore (prezzi Cardmarket)',
  spent: 'Spesa',
  gainLoss: 'Guadagno / perdita',
  gainLossNote: 'Solo sulle carte con prezzo pagato e prezzo di mercato.',
  valueNote:
    'Valore: prezzo trend Cardmarket della versione, per il numero di copie. Il trend non ' +
    'tiene conto delle condizioni.',
  pricesLoading: 'Aggiorno i prezzi…',
  unitPrice: 'Trend a copia',
  value: 'Valore',
  paid: 'Pagato',
  less: 'Una copia in meno',
  more: 'Una copia in più',
  remove: 'Togli',
  removeConfirm: (name: string) => `Togliere ${name} dalla collezione?`,
  exportCsv: 'Esporta CSV',
  sell: 'Metti in vendita',
  sellIntro:
    'Pubblica prima l’annuncio su Subito.it, Vinted o Cardmarket, poi incolla qui il suo link: ' +
    'chi apre questa carta su Cardoscope lo vedrà per 30 giorni. La vendita avviene sul sito ' +
    'dell’annuncio. Su Cardmarket l’offerta non ha un link suo: incolla la tua pagina venditore ' +
    '(…/Users/nome/Offers/Singles) o la pagina della carta.',
  listingLink: 'Link dell’annuncio',
  platforms: { subito: 'Subito.it', vinted: 'Vinted', cardmarket: 'Cardmarket' } as Record<string, string>,
  askingPrice: 'Prezzo richiesto (€)',
  trendHint: (price: string) => `trend Cardmarket ${price}`,
  publish: 'Pubblica',
  publishing: 'Pubblico…',
  close: 'Chiudi',
  listingPublished: 'Annuncio pubblicato: è nella pagina della carta per 30 giorni.',
  signInToSell: 'Accedi per mettere in vendita le tue carte.',
  listingDuplicate: 'Questo annuncio è già su Cardoscope.',
  tooManyListings: 'Hai raggiunto il limite di annunci: riprova domani o chiudi quelli venduti.',
  badListingLink:
    'Incolla il link di un annuncio: su Subito.it finisce con “.htm”, su Vinted contiene ' +
    '“/items/”, su Cardmarket è la tua pagina venditore o la pagina di una carta Pokémon.',
  badAskingPrice: 'Il prezzo deve essere tra 0,01 e 100.000 €.',
  listingRejected: 'Annuncio non valido: controlla i dati.',
  openOn: (site: string) => `Apri su ${site}`,
  forSaleTitle: 'In vendita dagli utenti',
  listingsCount: (count: number) => (count === 1 ? '1 annuncio' : `${count} annunci`),
  noListings: 'Nessun annuncio per questa carta.',
  sellFromCollection: 'Hai questa carta? Mettila in vendita dalla collezione.',
  listingsDisclaimer:
    'Annunci pubblicati dagli utenti su Subito.it, Vinted e Cardmarket: Cardoscope non li ' +
    'verifica e non partecipa alla vendita. Paga solo con i sistemi protetti del sito dell’annuncio.',
  yourListing: 'Tuo',
  publishedOn: (date: string) => `Pubblicato il ${date}`,
  report: 'Segnala',
  reported: 'Segnalato',
  reportReason: 'Motivo',
  reportReasons: {
    not_for_sale: 'Non è più in vendita',
    wrong_card: 'Carta diversa',
    scam: 'Sospetta truffa',
    offensive: 'Contenuto offensivo o illegale',
    other: 'Altro',
  } as Record<string, string>,
  sendReport: 'Invia segnalazione',
  myListings: 'I miei annunci',
  myListingsNote:
    'Un annuncio resta visibile 30 giorni: rinnovalo se è ancora in vendita. Quelli chiusi ' +
    'vengono cancellati dopo 30 giorni.',
  listingStatus: {
    active: 'Attivo',
    expired: 'Scaduto',
    sold: 'Venduto',
    removed: 'Rimosso',
    hidden: 'Nascosto',
  } as Record<string, string>,
  visibleUntil: (date: string) => `Visibile fino al ${date}`,
  hiddenNote: 'Nascosto dopo le segnalazioni di altri utenti. Per chiarimenti scrivi al contatto nei termini d’uso.',
  renew: 'Rinnova',
  markSold: 'Venduto',
  removeListing: 'Rimuovi',
  removeListingConfirm: 'Rimuovere l’annuncio da Cardoscope? Sul sito dell’annuncio resta com’è.',
  valueHistory: 'Valore nel tempo',
  valueHistoryNote:
    'Valore delle carte che hai oggi, giorno per giorno, ai prezzi trend Cardmarket; non ' +
    'tiene conto di quando le hai aggiunte. Nei giorni in cui una carta non ha prezzo si usa ' +
    'il più vicino.',
  unpricedCards: (count: number) =>
    count === 1
      ? '1 carta non ha prezzi in questo periodo ed è esclusa.'
      : `${count} carte non hanno prezzi in questo periodo e sono escluse.`,
  sinceDay: (date: string) => `dal ${date}`,
  valueChartLabel: (days: number, from: string, to: string, last: string) =>
    `Grafico del valore della collezione: ${days} giorni dal ${from} al ${to}, valore ` +
    `attuale ${last}. Usa le frecce per scorrere i giorni.`,
  accountTitle: 'Salvataggio online',
  accountPitch:
    'Accedi con la tua email per salvare la collezione online e ritrovarla sugli altri ' +
    'dispositivi. Niente password: ti mandiamo un codice.',
  email: 'Email',
  sendCode: 'Mandami il codice',
  sending: 'Invio…',
  codeSent: (email: string) =>
    `Ti abbiamo mandato un codice di 6 cifre a ${email}. Vale 15 minuti: controlla anche lo spam.`,
  code: 'Codice',
  signIn: 'Accedi',
  signingIn: 'Accesso…',
  wrongCode: (left: number) => `Codice sbagliato. Tentativi rimasti: ${left}.`,
  codeExpired: 'Il codice è scaduto o hai fatto troppi tentativi. Chiedine uno nuovo.',
  newCode: 'Mandami un nuovo codice',
  otherEmail: 'Usa un’altra email',
  signInTerms: 'Accedendo confermi di avere almeno 14 anni e accetti i ',
  and: ' e l’',
  privacy: 'Informativa sulla privacy',
  terms: 'Termini d’uso',
  legalUpdated: (date: string) => `Ultimo aggiornamento: ${date}`,
  invalidEmail: 'Indirizzo email non valido.',
  tooManyCodes: 'Hai chiesto troppi codici: riprova tra un’ora.',
  robotCheckFailed: 'Il controllo anti-robot non è andato a buon fine: riprova.',
  adLabel: 'Annunci',
  rewardOffer: (n: number) => `Guarda un breve video: niente pubblicità per le prossime ${n} scansioni`,
  privacyChoices: 'Impostazioni privacy e cookie',
  robotCheckWaiting: 'Un attimo: controllo che tu non sia un robot…',
  mailFailed: 'Non riesco a mandare l’email. Riprova più tardi.',
  accountUnreachable: 'Il servizio account non risponde. Riprova più tardi.',
  accountUnavailable: 'Il salvataggio online non è disponibile in questo momento.',
  signedInAs: (email: string) => `Accesso come ${email}`,
  syncStates: { saved: 'Salvata online', saving: 'Salvataggio…', error: 'Non salvata online: riprovo alla prossima modifica' },
  signOut: 'Esci',
  signOutFailed: 'Non riesco a salvare online le ultime modifiche: per non perderle, resti dentro. Riprova tra poco.',
  deleteAccount: 'Elimina account',
  deleteConfirm:
    'Eliminare l’account? La collezione salvata online e quella su questo dispositivo verranno ' +
    'cancellate per sempre. Se vuoi tenerla, prima esporta il CSV.',
  csvHeaders: [
    'card_id',
    'nome',
    'espansione',
    'numero',
    'versione',
    'condizione',
    'quantita',
    'prezzo_pagato_eur',
    'trend_eur',
    'valore_eur',
    'aggiunta_il',
  ],
}

export type Strings = typeof it

const en: Strings = {
  locale: 'en-GB',
  tagline: 'Recognizes Pokémon cards from their printed code and shows the Cardmarket price.',
  navScan: 'Scan',
  navSearch: 'Search',
  language: 'Language',
  credits:
    'Card data: TCGdex (Pokémon), Scryfall (Magic) · Prices: Cardmarket price guide, ' +
    'checked several times a day',
  disclaimer:
    'An independent project, neither affiliated with nor endorsed by Nintendo, The Pokémon ' +
    'Company, Creatures, GAME FREAK, Wizards of the Coast or Scryfall. Pokémon, Magic: The ' +
    'Gathering and card and character names are trademarks of their owners.',
  loading: 'Loading…',
  error: (message: string) => `Error: ${message}`,
  serverDown: 'The server is not answering. Is the backend running?',
  pageNotFound: 'This page does not exist.',
  siteDescription:
    'Scan a Pokémon card: recognition, Cardmarket prices with history and a condition estimate.',
  cardDescription: (name: string, set: string, number: string) =>
    `${name} (${set} ${number}): Cardmarket price, price history and a condition estimate from a photo.`,
  goHome: 'Back to scanning',
  quickTitle: 'Batch scan',
  quickIntro:
    'Hold your cards in front of the camera one after the other: each one is recognized by ' +
    'itself and added to the list. Front only, no condition estimate.',
  modesLabel: 'Kind of scan',
  modeSingle: 'Single scan',
  modeSingleText: 'One card, front and back, with a condition estimate',
  modeQuick: 'Batch scan',
  modeQuickText: 'Many cards in a row, front only',
  quickTip1: 'Hold the phone 20–30 cm from the card, on a dark, plain background.',
  quickTip2:
    'Put the whole card inside the frame and hold it still for a moment: the photo is ' +
    'taken by itself. If it isn’t, tap the picture or «Take now». Then change card.',
  quickTip3: 'Avoid glare: no direct light on the card, take it out of its sleeve if you can.',
  quickStart: 'Start the camera',
  quickResume: 'Keep scanning',
  quickStop: 'Done',
  quickTakeNow: 'Take now',
  quickTapHint: 'You can also tap the picture to take the photo at once.',
  quickHold: 'Hold the card still inside the frame…',
  quickNext: 'Got it. Next card.',
  quickWait: (n: number) => `Reading ${n === 1 ? 'one card' : `${n} cards`}, just a moment…`,
  quickMissed:
    'No card to read. Hold it closer, straighter or out of the glare, then move it slightly.',
  quickPending: 'Reading…',
  quickCount: (n: number) => (n === 1 ? '1 card' : `${n} cards`),
  quickValue: 'value',
  quickReading: (n: number) => `${n} being read`,
  quickAddAll: 'Add to collection',
  quickAdded: (n: number) => (n === 1 ? '1 card added to the collection.' : `${n} cards added to the collection.`),
  quickClear: 'Clear',
  quickClearConfirm: 'Clear the batch scan list?',
  quickRemove: 'Remove',
  quickLess: 'One copy less',
  quickMore: 'One copy more',
  quickNote:
    'Value: Cardmarket trend of the normal version. Cards are added as the normal version ' +
    'with no condition: you can change them in the collection.',
  quickNoneYet: 'No card recognized so far.',
  quickFull: (n: number) => `You reached the ${n} photos of this session. Clear the list to start again.`,

  scanTitle: 'Scan a card',
  scanIntro:
    'Take a photo of the front: the card is recognized from the code printed at the bottom. ' +
    'Add the back for a condition estimate.',
  front: 'Front',
  frontHint: 'Required',
  backSide: 'Back',
  backHint: 'Optional, for the condition',
  takePhoto: 'Take photo',
  uploadPhoto: 'Upload photo',
  fromGallery: 'From gallery',
  dropHere: 'or drop an image here',
  removePhoto: 'Remove',
  cameraTitle: (side: string) => `Take the photo: ${side.toLowerCase()}`,
  cameraStarting: 'Starting the camera…',
  cameraHint: 'Hold the card inside the frame, 20–30 cm from the camera, on a dark background.',
  checkPhoto: 'Check that the code at the bottom of the card is readable.',
  capture: 'Capture',
  usePhoto: 'Use this photo',
  retake: 'Retake',
  switchCamera: 'Switch camera',
  cancel: 'Cancel',
  cameraDenied:
    "The browser isn't allowed to use the camera. Allow it from the icon next to the " +
    'address, or upload a photo.',
  cameraMissing: 'No camera found. Upload a photo.',
  cameraBusy: 'The camera is already used by another app.',
  cameraFailed: (message: string) => `Can't start the camera: ${message}`,
  photoOf: (side: string) => `Photo: ${side}`,
  photoTips: 'Fit the whole card, on a dark matte surface, with even light and no glare.',
  scan: 'Scan',
  scanning: 'Scanning…',
  scanSteps: [
    'Finding the card in the photo…',
    'Straightening it…',
    'Reading the code at the bottom…',
    'Looking it up in the catalog…',
    'Measuring the borders…',
  ],
  caught: 'Got it!',
  matched: 'Card recognized:',
  ambiguous: (code: string) => `Code ${code} fits several cards. Which one is yours?`,
  unreadable:
    "I can't read the code at the bottom of the card. Try a sharper, well-lit photo, " +
    'or search for the card by hand.',
  notFound: (code: string) => `Code ${code} matches no card in the catalog.`,
  otherSets:
    'The catalog has the international sets (English, Italian and the other European ' +
    "languages). Japanese, Chinese and Korean cards have sets of their own and aren't in it.",
  searchByHand: 'Search by hand',
  scanGameLabel: 'Card game',
  scanGameNames: { pokemon: 'Pokémon', magic: 'Magic' } as Record<string, string>,
  scanMagicNote:
    'Magic: we find the card from the code at the bottom left (set code and number) or, on older cards, from its name. Condition estimates for Magic are coming later.',

  searchTitle: 'Search for a card',
  searchLabel: 'Card name or code',
  searchPlaceholder: 'Pikachu, or SVI 025/198',
  searchHint: 'By name, or with the code printed at the bottom of the card.',
  searchGame: 'Game',
  searchPlaceholderGame: { magic: 'Llanowar Elves, or DMU 123' },
  searchHintGame: {
    magic: 'By name (in English), or with the set code and number printed at the bottom left.',
  },
  foil: 'Foil',
  printTags: { showcase: 'Showcase', extendedart: 'Extended art', borderless: 'Borderless', fullart: 'Full art', retro: 'Retro frame', etched: 'Etched foil', inverted: 'Inverted', prerelease: 'Prerelease', stamped: 'Promo stamp', promopack: 'Promo pack', serialized: 'Serialized', textured: 'Textured foil', galaxyfoil: 'Galaxy foil', surgefoil: 'Surge foil', doublerainbow: 'Double rainbow', buyabox: 'Buy-a-box', bundle: 'Bundle', boxtopper: 'Box topper', gilded: 'Gilded foil', halofoil: 'Halo foil' } as Record<string, string>,
  quickFoilHint: 'Foil: recognized from the ★ star in the code (cards from 2015). Older foils have none: tap to mark it.',
  sourceCredit: {
    magic: 'Card data and image: Scryfall. Image unaltered, as Scryfall asks.',
  },
  searchedAsCode: (code: string) => `Searched as a code: ${code}`,
  results: (count: number) => (count === 1 ? '1 card' : `${count} cards`),
  noResults: 'No cards found.',
  noPrice: 'No price',
  noImage: 'No image yet',
  noImageNote: 'The catalog this card comes from (TCGdex or Scryfall) has no image of it yet.',

  number: 'no.',
  rarity: 'Rarity',
  category: 'Category',
  hp: 'HP',
  types: 'Types',
  illustrator: 'Illustrator',
  released: 'Released',
  printedAs: 'Printed as',
  categories: { Pokemon: 'Pokémon', Trainer: 'Trainer', Energy: 'Energy' },
  typeNames: {},
  variants: {
    normal: 'Normal',
    reverse: 'Reverse holo',
    holo: 'Holo',
    firstEdition: 'First edition',
    wPromo: 'W Promo',
  },
  cardNotFound: 'Card not found.',

  prices: 'Cardmarket prices',
  openCardmarket: 'Open on Cardmarket',
  searchCardmarket: 'Search on Cardmarket',
  priceGuideOf: (date: string) => `Price guide of ${date}`,
  trend: 'Trend',
  low: 'Low',
  avg7: '7-day average',
  avg30: '30-day average',
  noPrices: 'This card has no Cardmarket price.',
  sharedWith:
    'The same Cardmarket product is linked to these cards too, so the prices may be ' +
    'those of one of them:',

  history: 'Trend price over time',
  variant: 'Version',
  period: 'Period',
  ranges: { 30: '30 days', 90: '3 months', 365: '1 year' },
  noHistory: 'No trend price saved in this period.',
  onePoint: (price: string, date: string) =>
    `So far there is one day of prices: ${price} on ${date}. ` +
    'The history grows by one day at a time.',
  chartLabel: (days: number, from: string, to: string, last: string) =>
    `Trend price chart: ${days} days from ${from} to ${to}, last price ${last}. ` +
    'Use the arrow keys to move through the days.',
  showTable: 'Show the data as a table',
  date: 'Date',
  price: 'Price',

  conditionTitle: 'Condition from your photos',
  indicative: 'Indicative estimate',
  noEstimate: 'No overall estimate',
  frontCentering: 'Front centering',
  backCentering: 'Back centering',
  leftRight: 'left-right',
  topBottom: 'top-bottom',
  borderSides: { left: 'left', right: 'right', top: 'top', bottom: 'bottom' },
  widerBy: (side: string, mm: string) => `${side} border ${mm} mm wider`,
  whitening: 'Edge whitening (back)',

  navCollection: 'Collection',
  navHelp: 'Help',
  help: {
    title: 'Help',
    intro: 'Something wrong? Write to us: we read every report and answer by email.',
    reportTitle: 'Report a problem',
    about: 'What is it about',
    categories: {
      scansione: 'A card recognized wrongly',
      prezzo: 'A wrong price',
      collezione: 'The collection or online saving',
      annunci: 'A listing',
      account: 'The account',
      altro: 'Other',
    },
    subject: 'In short',
    body: 'What happened',
    bodyPlaceholder: 'What you were doing, what you expected, what happened instead.',
    send: 'Send the report',
    sent: (number: string) => `Report ${number} sent. We will answer by email.`,
    tooMany: 'You have already sent several reports today. Try again tomorrow or write to us by email.',
    signedOut: 'To send a report from the app, sign in with your email. Or write to us directly:',
    email: 'Write to info@cardoscope.app',
    shopTitle: 'Your shop',
    shopText: 'For the shop’s customers: guided disputes for the most common cases and the list of open ones.',
    openDispute: 'Open a dispute',
    disputes: 'List of disputes',
    shopReport: 'Reports you send from here arrive with your shop’s details.',
    error: 'The report could not be sent. Try again.',
  },
  addTitle: 'In your collection',
  ownedCount: (count: number) =>
    count === 0 ? 'Not in your collection yet.' : count === 1 ? 'You have 1 copy.' : `You have ${count} copies.`,
  seeCollection: 'See the collection',
  condition: 'Condition',
  conditionUnknown: 'Not given',
  fromScan: 'from the scan',
  quantity: 'Quantity',
  purchasePrice: 'Price paid (€, per copy)',
  optional: 'optional',
  addToCollection: 'Add to collection',
  added: 'Added to the collection.',
  collectionTitle: 'My collection',
  collectionLocal:
    'The collection is saved only in this browser, on this device. Export it now and then: ' +
    'clearing the browser data deletes it.',
  collectionEmpty: 'The collection is empty. Scan or search for a card and add it from its page.',
  copies: (count: number) => (count === 1 ? '1 copy' : `${count} copies`),
  cardsCount: 'Cards',
  marketValue: 'Value (Cardmarket prices)',
  spent: 'Spent',
  gainLoss: 'Gain / loss',
  gainLossNote: 'Only for cards with both a price paid and a market price.',
  valueNote:
    'Value: Cardmarket trend price of the printing, times the copies. The trend does not ' +
    'account for condition.',
  pricesLoading: 'Updating prices…',
  unitPrice: 'Trend per copy',
  value: 'Value',
  paid: 'Paid',
  less: 'One copy less',
  more: 'One copy more',
  remove: 'Remove',
  removeConfirm: (name: string) => `Remove ${name} from the collection?`,
  exportCsv: 'Export CSV',
  sell: 'Sell',
  sellIntro:
    'First publish the listing on Subito.it, Vinted or Cardmarket, then paste its link here: ' +
    'whoever opens this card on Cardoscope will see it for 30 days. The sale happens on the ' +
    'listing’s site. On Cardmarket an offer has no link of its own: paste your seller page ' +
    '(…/Users/name/Offers/Singles) or the card’s page.',
  listingLink: 'Listing link',
  platforms: { subito: 'Subito.it', vinted: 'Vinted', cardmarket: 'Cardmarket' },
  askingPrice: 'Asking price (€)',
  trendHint: (price: string) => `Cardmarket trend ${price}`,
  publish: 'Publish',
  publishing: 'Publishing…',
  close: 'Close',
  listingPublished: 'Listing published: it is on the card’s page for 30 days.',
  signInToSell: 'Sign in to sell your cards.',
  listingDuplicate: 'This listing is already on Cardoscope.',
  tooManyListings: 'You reached the listings limit: try again tomorrow or close the sold ones.',
  badListingLink:
    'Paste the link of a listing: on Subito.it it ends in “.htm”, on Vinted it contains ' +
    '“/items/”, on Cardmarket it is your seller page or a Pokémon card’s page.',
  badAskingPrice: 'The price must be between €0.01 and €100,000.',
  listingRejected: 'Invalid listing: check the details.',
  openOn: (site: string) => `Open on ${site}`,
  forSaleTitle: 'For sale by users',
  listingsCount: (count: number) => (count === 1 ? '1 listing' : `${count} listings`),
  noListings: 'No listings for this card.',
  sellFromCollection: 'Have this card? Sell it from your collection.',
  listingsDisclaimer:
    'Listings published by users on Subito.it, Vinted and Cardmarket: Cardoscope does not ' +
    'check them and takes no part in the sale. Only pay with the listing site’s protected payment.',
  yourListing: 'Yours',
  publishedOn: (date: string) => `Published on ${date}`,
  report: 'Report',
  reported: 'Reported',
  reportReason: 'Reason',
  reportReasons: {
    not_for_sale: 'No longer for sale',
    wrong_card: 'Different card',
    scam: 'Looks like a scam',
    offensive: 'Offensive or illegal content',
    other: 'Other',
  },
  sendReport: 'Send report',
  myListings: 'My listings',
  myListingsNote:
    'A listing stays visible for 30 days: renew it if it is still for sale. Closed ones are ' +
    'deleted after 30 days.',
  listingStatus: {
    active: 'Active',
    expired: 'Expired',
    sold: 'Sold',
    removed: 'Removed',
    hidden: 'Hidden',
  },
  visibleUntil: (date: string) => `Visible until ${date}`,
  hiddenNote: 'Hidden after reports from other users. For questions, write to the contact in the terms of use.',
  renew: 'Renew',
  markSold: 'Sold',
  removeListing: 'Remove',
  removeListingConfirm: 'Remove the listing from Cardoscope? On the listing’s site it stays as it is.',
  valueHistory: 'Value over time',
  valueHistoryNote:
    'Value of the cards you have today, day by day, at Cardmarket trend prices; it does not ' +
    'account for when you added them. On days when a card has no price, the nearest one is ' +
    'used.',
  unpricedCards: (count: number) =>
    count === 1
      ? '1 card has no prices in this period and is left out.'
      : `${count} cards have no prices in this period and are left out.`,
  sinceDay: (date: string) => `since ${date}`,
  valueChartLabel: (days: number, from: string, to: string, last: string) =>
    `Collection value chart: ${days} days from ${from} to ${to}, value now ${last}. ` +
    'Use the arrow keys to move through the days.',
  accountTitle: 'Online saving',
  accountPitch:
    'Sign in with your e-mail to save the collection online and find it on your other ' +
    'devices. No password: we send you a code.',
  email: 'E-mail',
  sendCode: 'Send me the code',
  sending: 'Sending…',
  codeSent: (email: string) =>
    `We sent a 6-digit code to ${email}. It works for 15 minutes: check the spam folder too.`,
  code: 'Code',
  signIn: 'Sign in',
  signingIn: 'Signing in…',
  wrongCode: (left: number) => `Wrong code. Tries left: ${left}.`,
  codeExpired: 'The code has expired or was tried too many times. Ask for a new one.',
  newCode: 'Send me a new code',
  otherEmail: 'Use another e-mail',
  signInTerms: 'By signing in you confirm you are at least 14 and accept the ',
  and: ' and the ',
  privacy: 'Privacy policy',
  terms: 'Terms of use',
  legalUpdated: (date: string) => `Last updated: ${date}`,
  invalidEmail: 'Invalid e-mail address.',
  tooManyCodes: 'Too many codes requested: try again in an hour.',
  robotCheckFailed: 'The robot check failed: try again.',
  adLabel: 'Advertisements',
  rewardOffer: (n: number) => `Watch a short video: no ads for your next ${n} scans`,
  privacyChoices: 'Privacy and cookie settings',
  robotCheckWaiting: 'Just a moment: checking you are not a robot…',
  mailFailed: 'Can’t send the e-mail. Try again later.',
  accountUnreachable: 'The account service is not answering. Try again later.',
  accountUnavailable: 'Online saving is not available right now.',
  signedInAs: (email: string) => `Signed in as ${email}`,
  syncStates: { saved: 'Saved online', saving: 'Saving…', error: 'Not saved online: retrying at the next change' },
  signOut: 'Sign out',
  signOutFailed: 'Can’t save your latest changes online: to keep them, you stay signed in. Try again shortly.',
  deleteAccount: 'Delete account',
  deleteConfirm:
    'Delete the account? The collection saved online and the one on this device will be ' +
    'deleted for good. To keep it, export the CSV first.',
  csvHeaders: [
    'card_id',
    'name',
    'set',
    'number',
    'printing',
    'condition',
    'quantity',
    'price_paid_eur',
    'trend_eur',
    'value_eur',
    'added_on',
  ],
}

export const STRINGS: Record<Lang, Strings> = { it, en }

/** Cardmarket's own names for its condition scale, the same in every language. */
/** Cardmarket's scale, best first, with its short codes. */
export const CONDITION_SCALE: [Condition, string][] = [
  ['mint', 'MT'],
  ['near_mint', 'NM'],
  ['excellent', 'EX'],
  ['good', 'GD'],
  ['light_played', 'LP'],
  ['played', 'PL'],
  ['poor', 'PO'],
]

export const CONDITION_NAMES: Record<Condition, string> = {
  mint: 'Mint',
  near_mint: 'Near Mint',
  excellent: 'Excellent',
  good: 'Good',
  light_played: 'Light Played',
  played: 'Played',
  poor: 'Poor',
}

export const LangContext = createContext<{ lang: Lang; t: Strings }>({ lang: 'it', t: it })

export function useLang() {
  return useContext(LangContext)
}
