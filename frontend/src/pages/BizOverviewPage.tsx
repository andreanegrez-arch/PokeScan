// Riepilogo: the shop at a glance. Stock (pieces, value at cost and at
// price, cards still for more than 90 days, without a price), shipments in
// progress (to be paid, to ship, late, travelling, in trouble), the ones
// closed this month, the month by channel and the orders to look at first.
import { useEffect, useState } from 'react'
import { CHANNEL_LABEL, GAME_LABEL, STATUS_LABEL, ops, day, eur, gameParts, gamesParam, type Overview } from '../businessOps'
import { BizGameFilter } from '../components/BizGameFilter'
import { BizShell, Kpi, errorText } from '../components/BizShell'
import { paths, useTitle } from '../router'

const TRACKING: Record<string, string> = {
  etichetta_creata: 'Etichetta pronta', in_transito: 'In viaggio', in_consegna: 'In consegna', consegnato: 'Consegnato',
  eccezione: 'Problema in consegna', in_giacenza: 'In giacenza', reso_al_mittente: 'Torna al mittente',
}

/** One step of the shipments' flow, as a bar sized on the biggest. */
function Flow({ items }: { items: { label: string; value: number; tone?: 'bad' | 'warn' | 'good' }[] }) {
  const top = Math.max(1, ...items.map((i) => i.value))
  return (
    <ul className="ov-flow">
      {items.map((i) => (
        <li key={i.label} className={i.tone ? `ov-${i.tone}` : undefined}>
          <span className="ov-flow-label">{i.label}</span>
          <span className="ov-flow-bar" aria-hidden="true">
            <span style={{ width: `${(100 * i.value) / top}%` }} />
          </span>
          <strong className="ov-flow-value">{i.value}</strong>
        </li>
      ))}
    </ul>
  )
}

export function BizOverviewPage() {
  useTitle('Riepilogo')
  const [data, setData] = useState<Overview | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [games, setGames] = useState<string[]>([])

  useEffect(() => {
    ops.overview(gamesParam(games)).then(setData).catch((e) => setError(errorText(e)))
  }, [games.join(',')])

  const s = data?.stock
  const sh = data?.shipments
  return (
    <BizShell section="riepilogo" title="Riepilogo">
      {error && <p className="error">{error}</p>}
      {data && <BizGameFilter games={data.games ?? {}} value={games} onChange={setGames} />}
      {data && data.game && (
        <p className="muted small">
          I numeri qui sotto sono solo di {data.game.split(',').map((g) => GAME_LABEL[g] ?? g).join(' e ')}: per gli ordini con carte di
          altri giochi contano solo le righe di {data.game.includes(',') ? 'questi giochi' : 'questo gioco'}.
        </p>
      )}
      {data && s && sh && (
        <>
          <section className="bx-card">
            <div className="bx-row spread">
              <h2>Giacenza</h2>
              <a href={paths.bizInventory}>Apri l’inventario</a>
            </div>
            {s.products === 0 && (
              <p className="imp-invite">
                Il magazzino è vuoto. Hai già le carte in un foglio Excel, su Cardmarket o nel gestionale?{' '}
                <a href={paths.bizImport}>Importa il tuo inventario</a> senza scansionarle (Business Pro).
              </p>
            )}
            <div className="bx-kpis">
              <Kpi label={`Carte in magazzino (${s.products} prodotti)`} value={String(s.cards)} parts={gameParts(data.by_game, (g) => g.cards, String)} />
              <Kpi label="Valore a costo" value={eur(s.value_at_cost)} parts={gameParts(data.by_game, (g) => g.value_at_cost, eur)} />
              <Kpi label="Valore ai prezzi di vendita" value={eur(s.value_at_price)} tone="gold" parts={gameParts(data.by_game, (g) => g.value_at_price, eur)} />
              <Kpi label="Margine potenziale" value={eur(s.potential_margin)} tone={s.potential_margin >= 0 ? 'good' : 'bad'}
                parts={gameParts(data.by_game, (g) => g.potential_margin, eur)} />
            </div>
            <ul className="ov-notes">
              <li className={s.aging.cards > 0 ? 'ov-warn' : undefined}>
                <strong>{s.aging.cards}</strong> carte ferme da più di {s.aging.days} giorni ({s.aging.products} prodotti, {eur(s.aging.value_at_cost)} a costo)
              </li>
              <li className={s.no_price > 0 ? 'ov-warn' : undefined}>
                <strong>{s.no_price}</strong> prodotti in magazzino senza prezzo di vendita
              </li>
              <li>
                <strong>{s.reserved}</strong> copie riservate a ordini da spedire · <strong>{s.sold_out}</strong> prodotti esauriti
              </li>
            </ul>
          </section>

          <section className="bx-card">
            <div className="bx-row spread">
              <h2>Spedizioni in corso · {sh.open}</h2>
              <a href={paths.bizOrders()}>Apri gli ordini</a>
            </div>
            <Flow
              items={[
                { label: 'Da pagare', value: sh.da_pagare },
                { label: 'Da spedire', value: sh.da_spedire, tone: sh.in_ritardo > 0 ? 'warn' : undefined },
                { label: '… di cui in ritardo (più di 2 giorni)', value: sh.in_ritardo, tone: sh.in_ritardo > 0 ? 'bad' : undefined },
                { label: 'In viaggio', value: sh.in_viaggio, tone: 'good' },
                { label: 'Problemi in consegna o in giacenza', value: sh.problemi, tone: sh.problemi > 0 ? 'bad' : undefined },
              ]}
            />
            {data.to_watch.length > 0 && (
              <>
                <h3>Da guardare per primi</h3>
                <div className="ov-scroll">
                  <table className="bx-table ov-watch">
                    <thead>
                      <tr><th>Ordine</th><th>Canale</th><th>Cliente</th><th>Stato</th><th>Del</th><th>Totale</th></tr>
                    </thead>
                    <tbody>
                      {data.to_watch.map((o) => (
                        <tr key={o.id} className={o.trouble ? 'ov-bad' : o.late ? 'ov-warn' : undefined}>
                          <td><a href={paths.bizOrders(o.id)}>{o.number}</a></td>
                          <td>{CHANNEL_LABEL[o.channel] ?? o.channel}</td>
                          <td>{o.buyer ?? '–'}{o.country ? ` (${o.country})` : ''}</td>
                          <td>
                            {o.status === 'spedito' && o.tracking_status ? TRACKING[o.tracking_status] ?? o.tracking_status : STATUS_LABEL[o.status]}
                            {o.late && ' · in ritardo'}
                          </td>
                          <td>{day(o.placed_at)}</td>
                          <td>{eur(o.total)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </>
            )}
          </section>

          <div className="ov-two">
            <section className="bx-card">
              <h2>Chiuse questo mese</h2>
              <div className="bx-kpis">
                <Kpi label={`Consegnate (${eur(data.closed_this_month.delivered_total)})`} value={String(data.closed_this_month.delivered)} tone="good"
                  parts={gameParts(data.by_game, (g) => g.delivered_total, eur)} />
                <Kpi label="Annullate" value={String(data.closed_this_month.cancelled)} />
                <Kpi label="Rimborsate" value={String(data.closed_this_month.refunded)} tone={data.closed_this_month.refunded > 0 ? 'bad' : undefined} />
              </div>
            </section>
            <section className="bx-card">
              <h2>Canali · questo mese</h2>
              {data.channels.length === 0 ? (
                <p className="bx-empty">Ancora nessun ordine questo mese.</p>
              ) : (
                <table className="bx-table">
                  <thead>
                    <tr><th>Canale</th><th>Ordini</th><th>Venduto</th><th>Aperti</th></tr>
                  </thead>
                  <tbody>
                    {data.channels.map((c) => (
                      <tr key={c.channel}>
                        <td>{CHANNEL_LABEL[c.channel] ?? c.channel}</td>
                        <td>{c.month_orders}</td>
                        <td>{eur(c.month_total)}</td>
                        <td>{c.open}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </section>
          </div>
        </>
      )}
    </BizShell>
  )
}
