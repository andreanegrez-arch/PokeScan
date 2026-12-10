# Cardoscope Arcipelago — materiale raccolto (versione per ragazzi)

Da sviluppare dopo Business. Stessi server e motore, pelle diversa.

## L'idea
Un **arcipelago**: ogni isola è un gioco di carte, con la sua storia, il suo layout e le sue quest. Il protocollo "Fairyworld" (documento di progetto `protocollo-fairyworld.md`) è l'isola di Pokémon, già prototipata.

| Isola | Gioco | Spunto per storia e layout |
|---|---|---|
| Isola di Cardoscope (pronta come prototipo) | Pokémon | perle, spiriti, il faro Cardoscopio, Mastro Oblio |
| Isola delle Rovine | Magic | biblioteca arcana, pergamene da decifrare (le carte), cinque torri dei colori |
| Isola del Duello | Yu-Gi-Oh! | arena e templi, tavolette di pietra con mostri sigillati |
| Isola dei Pirati | One Piece | porto, taverna, mappe del tesoro: ogni carta è un pezzo di mappa |
| Isola delle Sfere | Dragon Ball | montagne e tornei, raccogliere energia per l'aura |

Regola per tutte: **grafica originale**, mai elementi riconoscibili dei giochi (stesso discorso fatto per Pokémon).

## Riuso da Fairyworld
- Motore di scena: immagini pixel 196×282 a 2×, livelli animati in CSS, personaggio a 4 fotogrammi, dissolvenze tra scene, pannello comandi in basso (1/3).
- Meccaniche comuni: scansione in serie = raccolta (perle, pergamene, tavolette, pezzi di mappa), scansione singola = luogo "lente" che esamina la carta, collezione = casa/cameretta, annunci = bancarella e mercato, assistente = Lume (o uno spirito per isola).
- Barra di progresso per isola (luce del faro, anelli per set) e progresso dell'arcipelago (isole sbloccate).
- Sorgenti: `design/fairyworld/v3/` (generatori in Python e immagini).

## Quest (idee da sviluppare)
- Giornaliere leggere (scansiona 3 carte, controlla un prezzo) — niente obblighi né premi a pagamento.
- Di set: completa un'espansione → si accende un anello del faro / si apre una stanza.
- Di scoperta: visita tutte le isole che hanno almeno una carta tua.
- Di comunità (più avanti): mercato tra isole.

## Regole fisse
- Niente loot box: ogni ricompensa viene da carte vere scansionate.
- Pubblico dai 14 anni: niente pubblicità profilata ai minori (DSA), testi chiari, modalità rapida per chi non vuole animazioni.
- Prestazioni: animazioni ferme con la fotocamera aperta e con "riduci movimento".

## Documenti collegati (progetto Pokescan su claude.ai)
`storia-isola-cardoscope.md`, `protocollo-fairyworld.md`, `modello-impatto-gioco.md`, `implementazione-chatbot-ai-cardoscope-v1.md`.
