# Abbonamenti e store (Cardoscope Business)

## Come funziona nel codice
- Il negozio ha `plan` (`free`/`pro`), `plan_until` (scadenza) e `plan_source` (store). Un Pro scaduto torna Gratis da solo.
- `POST /account/business/subscription/webhook`: riceve gli eventi di **RevenueCat**. Protetto da `BUSINESS_WEBHOOK_SECRET` (header `Authorization: Bearer <segreto>`, impostato nel pannello di RevenueCat). Vuoto = spento.
  - `INITIAL_PURCHASE`, `RENEWAL`, `UNCANCELLATION`, `PRODUCT_CHANGE`, `NON_RENEWING_PURCHASE` → Pro fino a `expiration_at_ms`.
  - `EXPIRATION` → Gratis. `CANCELLATION`, `BILLING_ISSUE` → resta Pro fino alla scadenza.
  - Nell'app, RevenueCat va configurato con `app_user_id` = id del negozio (lo dà `/business/me`).

## Perché RevenueCat
Sugli store gli abbonamenti digitali passano per forza dai pagamenti di Apple e Google. RevenueCat unisce i due (e Stripe per il web) e manda un solo tipo di evento al server: è la stessa scelta di Pullaxy.

## Passi per gli store
1. Partita IVA e dati fiscali; account sviluppatore Apple (99 $/anno) e Google Play (25 $ una volta).
2. App con **Capacitor** sul frontend del ramo `business` (nome "Cardoscope Business"); fotocamera nativa per la scansione in serie.
3. Prodotti in abbonamento nei due store (es. mensile e annuale), stesso id prodotto in RevenueCat ("entitlement" `pro`).
4. SDK RevenueCat nell'app: acquisto, ripristino acquisti, gestione abbonamento.
5. Pagina "Abbonamento" nell'app (oggi c'è il riquadro del piano con "Abbonamento in arrivo").
6. Termini di vendita, recesso, privacy aggiornata; schede degli store con screenshot.
7. Programma piccoli sviluppatori: commissione 15% (Apple e Google).

## Da decidere (Andrea)
- Prezzo del Pro (mensile/annuale) e prova gratuita.
- Limite di scansioni del piano Gratis.
- Se servirà un piano "Negozio+" (più staff, più negozi).
