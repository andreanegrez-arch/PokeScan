// Ordini / Stato dell'ordine: orders by state from every channel; one
// order with its lines, money, tracking timeline, shipping, refunds and
// disputes.
import { useEffect, useState, type FormEvent } from 'react'
import { useBusiness } from '../business'
import { CHANNEL_LABEL, DISPUTE_STATUS_LABEL, STATUS_LABEL, ops, day, eur, type Order } from '../businessOps'
import { BizShell, Notice, errorText } from '../components/BizShell'
import { navigate, paths, useTitle } from '../router'

const TABS = [
  { id: 'da_spedire', label: 'Da spedire' },
  { id: 'da_pagare', label: 'Da pagare' },
  { id: 'spedito', label: 'Spediti' },
  { id: 'consegnato', label: 'Consegnati' },
  { id: '', label: 'Tutti' },
]
const TRACKING_LABEL: Record<string, string> = {
  etichetta_creata: 'Spedizione registrata', in_transito: 'In viaggio', in_consegna: 'In consegna', consegnato: 'Consegnato',
  eccezione: 'Problema in consegna', in_giacenza: 'In giacenza', reso_al_mittente: 'Torna al mittente',
}

export function BizOrdersPage({ orderId }: { orderId: string | null }) {
  useTitle('Ordini')
  const [tab, setTab] = useState('da_spedire')
  const [q, setQ] = useState('')
  const [data, setData] = useState<{ counts: Record<string, number>; orders: Order[] } | null>(null)
  const [error, setError] = useState('')
  const load = () => ops.orders({ status: tab, q: q.trim() }).then(setData).catch((e) => setError(errorText(e)))
  useEffect(() => {
    const t = setTimeout(load, 200)
    return () => clearTimeout(t)
  }, [tab, q])
  return (
    <BizShell section="ordini" title="Ordini">
      {error && <Notice text={error} tone="error" onClose={() => setError('')} />}
      <div className="bx-row spread">
        <div className="bx-tabs" role="tablist">
          {TABS.map((t) => (
            <button key={t.id} type="button" role="tab" aria-selected={tab === t.id} onClick={() => setTab(t.id)}>
              {t.label}{t.id && data?.counts[t.id] ? ` ${data.counts[t.id]}` : ''}
            </button>
          ))}
        </div>
        <label className="biz-field"><span>Cerca</span><input value={q} placeholder="Numero, cliente, tracking" onChange={(e) => setQ(e.target.value)} /></label>
      </div>
      <div className="bx-split">
        <ul className="bx-orders">
          {data?.orders.map((o) => (
            <li key={o.id}>
              <a href={paths.bizOrders(o.id)} aria-current={orderId === o.id ? 'true' : undefined}>
                <span className="bx-channel-head">
                  <strong>{o.number}</strong>
                  <span className={`bx-badge s-${o.status}`}>{STATUS_LABEL[o.status]}</span>
                </span>
                <span className="muted small">{CHANNEL_LABEL[o.channel]}{o.buyer_name ? ` · ${o.buyer_name}` : ''} · {day(o.placed_at)}</span>
                <span className="bx-row spread"><span>{eur(o.total)}</span>{o.oversold && <span className="bx-badge bad">Venduto oltre la giacenza</span>}</span>
              </a>
            </li>
          ))}
          {data && data.orders.length === 0 && <li className="bx-empty">Nessun ordine qui.</li>}
        </ul>
        {orderId && <OrderDetail id={orderId} onChange={load} />}
      </div>
    </BizShell>
  )
}

function OrderDetail({ id, onChange }: { id: string; onChange: () => void }) {
  const business = useBusiness()
  const owner = business.status === 'member' && business.shop.role === 'owner'
  const [order, setOrder] = useState<Order | null>(null)
  const [ship, setShip] = useState({ carrier: '', number: '' })
  const [refund, setRefund] = useState({ amount: '', reason: '', restock: false })
  const [notice, setNotice] = useState<{ text: string; tone: 'ok' | 'error' } | null>(null)
  const load = () => ops.order(id).then(setOrder).catch((e) => setNotice({ text: errorText(e), tone: 'error' }))
  useEffect(() => {
    load()
  }, [id])
  if (!order) return null
  const act = async (fn: () => Promise<Order>, ok: string) => {
    try {
      setOrder({ ...(await fn()), disputes: order.disputes })
      setNotice({ text: ok, tone: 'ok' })
      onChange()
    } catch (e) {
      setNotice({ text: errorText(e), tone: 'error' })
    }
  }
  const submitShip = (e: FormEvent) => {
    e.preventDefault()
    act(() => ops.ship(order.id, ship.carrier, ship.number), order.channel === 'ebay' ? 'Spedito: tracking inviato anche a eBay.' : 'Spedito.')
  }
  const submitRefund = (e: FormEvent) => {
    e.preventDefault()
    act(() => ops.refund(order.id, parseFloat(refund.amount.replace(',', '.')), refund.reason, refund.restock), 'Rimborso registrato; nota di credito nel gestionale.')
  }
  return (
    <article className="bx-card bx-order">
      <header className="bx-channel-head">
        <h2>{order.number}</h2>
        <span className={`bx-badge s-${order.status}`}>{STATUS_LABEL[order.status]}</span>
      </header>
      {notice && <Notice text={notice.text} tone={notice.tone} onClose={() => setNotice(null)} />}
      <p className="muted">
        {CHANNEL_LABEL[order.channel]}{order.external_id ? ` n. ${order.external_id}` : ''} · {order.buyer_name ?? 'Cliente al banco'} {order.buyer_country ? `(${order.buyer_country})` : ''} · {day(order.placed_at, true)}
      </p>
      <table className="biz-table">
        <tbody>
          {order.lines?.map((l) => <tr key={l.id}><th>{l.qty} × {l.title}<br /><span className="muted small">{l.sku}</span></th><td>{eur(l.unit_price * l.qty)}</td></tr>)}
          <tr><th>Spedizione</th><td>{eur(order.shipping)}</td></tr>
          <tr><th>Commissioni del canale</th><td>−{eur(order.fees)}</td></tr>
          {order.refunded > 0 && <tr><th>Rimborsato</th><td>−{eur(order.refunded)}</td></tr>}
          <tr><th>Totale pagato dal cliente</th><td><strong>{eur(order.total)}</strong></td></tr>
        </tbody>
      </table>

      {order.tracking_number && (
        <section>
          <h3>Spedizione</h3>
          <p>{order.carrier} · <a href={order.tracking_url ?? undefined} target="_blank" rel="noreferrer">{order.tracking_number}</a></p>
          <ol className="bx-timeline">
            {order.tracking?.map((t) => (
              <li key={`${t.at}${t.status}`}><strong>{TRACKING_LABEL[t.status] ?? t.status}</strong> {t.description} {t.location && <span className="muted">· {t.location}</span>} <span className="muted small">· {day(t.at, true)}</span></li>
            ))}
          </ol>
        </section>
      )}

      {order.status === 'pagato' && order.channel !== 'banco' && (
        <form className="bx-row" onSubmit={submitShip}>
          <label className="biz-field"><span>Corriere</span><input required value={ship.carrier} placeholder="Poste, BRT, GLS…" onChange={(e) => setShip({ ...ship, carrier: e.target.value })} /></label>
          <label className="biz-field grow"><span>Numero di tracking</span><input required value={ship.number} onChange={(e) => setShip({ ...ship, number: e.target.value })} /></label>
          <button className="button primary">Segna come spedito</button>
        </form>
      )}
      <div className="bx-row">
        {order.status === 'da_pagare' && <button type="button" className="button primary" onClick={() => act(() => ops.setStatus(order.id, 'pagato'), 'Segnato come pagato: carte scalate dal magazzino.')}>Segna come pagato</button>}
        {order.status === 'spedito' && <button type="button" className="button" onClick={() => act(() => ops.setStatus(order.id, 'consegnato'), 'Segnato come consegnato.')}>Segna come consegnato</button>}
        {['da_pagare', 'pagato'].includes(order.status) && (
          <button type="button" className="button" onClick={() => act(() => ops.setStatus(order.id, 'annullato'), order.status === 'pagato' ? 'Annullato: carte di nuovo disponibili, rimborso registrato.' : 'Annullato.')}>Annulla l'ordine</button>
        )}
        <button type="button" className="button" onClick={() => navigate(paths.bizHelp('contestazione', order.id))}>Apri una contestazione</button>
      </div>

      {owner && ['pagato', 'spedito', 'consegnato'].includes(order.status) && (
        <details className="bx-details">
          <summary>Rimborso</summary>
          <form className="bx-row" onSubmit={submitRefund}>
            <label className="biz-field small"><span>Importo €</span><input required inputMode="decimal" value={refund.amount} onChange={(e) => setRefund({ ...refund, amount: e.target.value })} /></label>
            <label className="biz-field grow"><span>Motivo</span><input required value={refund.reason} onChange={(e) => setRefund({ ...refund, reason: e.target.value })} /></label>
            <label className="bx-toggle"><input type="checkbox" checked={refund.restock} onChange={(e) => setRefund({ ...refund, restock: e.target.checked })} /> Le carte tornano in magazzino</label>
            <button className="button">Registra il rimborso</button>
          </form>
          {order.channel === 'ebay' && <p className="muted small">Il rimborso al cliente si fa su eBay; qui resta la registrazione per i conti e il gestionale.</p>}
        </details>
      )}

      {order.disputes && order.disputes.length > 0 && (
        <section>
          <h3>Contestazioni</h3>
          <ul className="bx-list">
            {order.disputes.map((d) => (
              <li key={d.id}><a href={paths.bizHelp('lista', undefined) + `&id=${d.id}`}>{d.number} · {d.kind_label}</a> <span className="bx-badge">{DISPUTE_STATUS_LABEL[d.status]}</span></li>
            ))}
          </ul>
        </section>
      )}
    </article>
  )
}
