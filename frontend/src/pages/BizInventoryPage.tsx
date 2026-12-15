// Inventario / Giacenza: what is in stock, at what cost and price, since
// when; each card's movements and price history; closed scanning sessions
// loaded into stock as purchases.
import { useEffect, useState, type FormEvent } from 'react'
import { listSessions, useBusiness, type BizSession } from '../business'
import { CONDITION_SHORT, ops, day, eur, type Move, type Product } from '../businessOps'
import { BizShell, Kpi, Notice, errorText } from '../components/BizShell'
import { paths, useTitle } from '../router'

const MOVE_LABEL: Record<string, string> = {
  carico_acquisto: 'Acquisto', carico_iniziale: 'Inventario importato', scarico_vendita: 'Vendita', storno_vendita: 'Vendita annullata', reso_cliente: 'Reso', rettifica: 'Rettifica', scarico_omaggio: 'Omaggio',
}

export function BizInventoryPage() {
  useTitle('Inventario')
  const business = useBusiness()
  const owner = business.status === 'member' && business.shop.role === 'owner'
  const [q, setQ] = useState('')
  const [filter, setFilter] = useState<'stock' | 'aging' | 'all'>('stock')
  const [data, setData] = useState<Awaited<ReturnType<typeof ops.products>> | null>(null)
  const [open, setOpen] = useState<string | null>(null)
  const [notice, setNotice] = useState<{ text: string; tone: 'ok' | 'error' } | null>(null)
  const load = () =>
    ops.products({ q: q.trim(), stock: filter === 'stock' ? 1 : undefined, aging: filter === 'aging' ? 60 : undefined, limit: 200 })
      .then(setData).catch((e) => setNotice({ text: errorText(e), tone: 'error' }))
  useEffect(() => {
    const t = setTimeout(load, 250)
    return () => clearTimeout(t)
  }, [q, filter])

  return (
    <BizShell
      section="inventario"
      title="Inventario"
      actions={<>
        {owner && <a className="button secondary" href={paths.bizImport}>Importa inventario <span className="imp-pro-tag">Pro</span></a>}
        <a className="button" href={paths.business}>Sessioni di scansione</a>
      </>}
    >
      {notice && <Notice text={notice.text} tone={notice.tone} onClose={() => setNotice(null)} />}
      {data && (
        <div className="bx-kpis">
          <Kpi label="Carte in magazzino" value={String(data.stock.cards)} />
          <Kpi label="Valore a costo" value={eur(data.stock.value_at_cost)} />
          <Kpi label="Valore ai prezzi di vendita" value={eur(data.stock.value_at_price)} tone="gold" />
        </div>
      )}
      <Purchases onDone={(n) => { setNotice(n); load() }} />
      <section className="bx-card">
        <div className="bx-row spread">
          <label className="biz-field grow"><span>Cerca</span><input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Nome, set o SKU" /></label>
          <div className="bx-tabs" role="tablist" aria-label="Filtro">
            {(['stock', 'aging', 'all'] as const).map((f) => (
              <button key={f} type="button" role="tab" aria-selected={filter === f} onClick={() => setFilter(f)}>
                {{ stock: 'Disponibili', aging: 'Ferme da 60+ giorni', all: 'Tutte' }[f]}
              </button>
            ))}
          </div>
        </div>
        <div className="biz-table-wrap">
          <table className="biz-table">
            <thead>
              <tr><th>Carta</th><th>Cond.</th><th>Lingua</th><th>In magazzino</th><th>Impegnate</th><th>Costo</th><th>Prezzo</th><th>Da giorni</th></tr>
            </thead>
            <tbody>
              {data?.products.map((p) => (
                <tr key={p.id} className={open === p.id ? 'open' : undefined}>
                  <th>
                    <button type="button" className="text-button" aria-expanded={open === p.id} onClick={() => setOpen(open === p.id ? null : p.id)}>{p.name}</button>
                    <span className="muted small"> {p.set_code} {p.number}</span>
                  </th>
                  <td>{CONDITION_SHORT[p.condition] ?? p.condition}</td>
                  <td>{p.lang.toUpperCase()}</td>
                  <td>{p.on_hand}</td>
                  <td>{p.reserved || ''}</td>
                  <td>{eur(p.cost)}</td>
                  <td>{eur(p.price)}</td>
                  <td>{p.days_in_stock ?? '–'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {data && data.products.length === 0 && (
          <p className="bx-empty">
            Niente qui. Le carte entrano in magazzino caricando una sessione di scansione chiusa
            {owner ? <>, oppure, se hai già un inventario in Excel, su Cardmarket o nel gestionale, <a href={paths.bizImport}>importalo</a> (Business Pro).</> : '.'}
          </p>
        )}
      </section>
      {open && <ProductDetail id={open} onDone={(n) => { setNotice(n); load() }} />}
    </BizShell>
  )
}

type Done = (n: { text: string; tone: 'ok' | 'error' }) => void

function ProductDetail({ id, onDone }: { id: string; onDone: Done }) {
  const [data, setData] = useState<{ product: Product; moves: Move[]; prices: { price: number; from: number }[] } | null>(null)
  const [price, setPrice] = useState('')
  const [adjust, setAdjust] = useState({ qty: '', note: '' })
  const load = () => ops.moves(id).then((d) => { setData(d); setPrice(d.product.price === null ? '' : String(d.product.price).replace('.', ',')) })
  useEffect(() => {
    load()
  }, [id])
  if (!data) return null
  const savePrice = async (e: FormEvent) => {
    e.preventDefault()
    try {
      await ops.setProduct(id, { price: parseFloat(price.replace(',', '.')) })
      onDone({ text: 'Prezzo aggiornato (anche su eBay e nel gestionale, se collegati).', tone: 'ok' })
      load()
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  const saveAdjust = async (e: FormEvent) => {
    e.preventDefault()
    try {
      await ops.adjust(id, Number(adjust.qty), adjust.note)
      setAdjust({ qty: '', note: '' })
      onDone({ text: 'Rettifica registrata.', tone: 'ok' })
      load()
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  return (
    <section className="bx-card">
      <h2>{data.product.name} <span className="muted small">{data.product.sku}</span></h2>
      <div className="bx-two">
        <form onSubmit={savePrice} className="bx-row">
          <label className="biz-field"><span>Prezzo di vendita €</span><input inputMode="decimal" value={price} onChange={(e) => setPrice(e.target.value)} /></label>
          <button className="button primary">Salva prezzo</button>
        </form>
        <form onSubmit={saveAdjust} className="bx-row">
          <label className="biz-field small"><span>+ / − pezzi</span><input type="number" value={adjust.qty} onChange={(e) => setAdjust({ ...adjust, qty: e.target.value })} /></label>
          <label className="biz-field grow"><span>Motivo</span><input value={adjust.note} placeholder="Inventario, carta rovinata…" onChange={(e) => setAdjust({ ...adjust, note: e.target.value })} /></label>
          <button className="button" disabled={!adjust.qty || !adjust.note}>Rettifica</button>
        </form>
      </div>
      <h3>Movimenti</h3>
      <ul className="bx-timeline">
        {data.moves.map((m) => (
          <li key={m.id}>
            <strong>{m.qty > 0 ? `+${m.qty}` : m.qty}</strong> {MOVE_LABEL[m.kind] ?? m.kind}
            {m.doc_id && <span className="muted"> · {m.doc_id}</span>}
            {m.unit_price !== null && <span className="muted"> · {eur(m.unit_price)}</span>}
            {m.note && <span className="muted"> · {m.note}</span>}
            <span className="muted small"> · {day(m.at, true)}</span>
          </li>
        ))}
      </ul>
      <h3>Storico prezzi</h3>
      <p className="muted small">Serve per gli sconti: il prezzo di riferimento è il più basso degli ultimi 30 giorni.</p>
      <ul className="bx-timeline">
        {data.prices.map((h) => <li key={h.from}>{eur(h.price)} <span className="muted small">dal {day(h.from)}</span></li>)}
      </ul>
    </section>
  )
}

function Purchases({ onDone }: { onDone: Done }) {
  const [sessions, setSessions] = useState<BizSession[]>([])
  const [form, setForm] = useState<{ id: string; total: string; seller: string; kind: 'privato' | 'azienda'; doc: string; pay: string } | null>(null)
  const load = async () => {
    const [all, purchases] = await Promise.all([listSessions(), ops.purchases()])
    const loaded = new Set(purchases.purchases.map((p) => p.session_id))
    setSessions(all.filter((s) => s.closed_at !== null && !loaded.has(s.id)))
  }
  useEffect(() => {
    load().catch(() => undefined)
  }, [])
  if (sessions.length === 0) return null
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!form) return
    try {
      const r = await ops.purchase(form.id, { total: parseFloat(form.total.replace(',', '.')), seller_name: form.seller, seller_kind: form.kind, seller_document: form.doc || undefined, payment_method: form.pay })
      setForm(null)
      onDone({ text: `Acquisto ${r.number} registrato: le carte sono in magazzino, con il costo ripartito per valore.`, tone: 'ok' })
      load()
    } catch (err) {
      onDone({ text: errorText(err), tone: 'error' })
    }
  }
  return (
    <section className="bx-card">
      <h2>Da caricare in magazzino</h2>
      <p className="muted">Sessioni chiuse: indica quanto hai pagato il lotto e a chi.</p>
      <ul className="bx-list">
        {sessions.map((s) => (
          <li key={s.id}>
            <span><strong>{s.name}</strong> <span className="muted small">{s.cards} carte · {day(s.closed_at)}</span></span>
            <button type="button" className="button" onClick={() => setForm({ id: s.id, total: '', seller: '', kind: 'privato', doc: '', pay: 'contanti' })}>Carica</button>
          </li>
        ))}
      </ul>
      {form && (
        <form className="bx-form-grid" onSubmit={submit}>
          <label className="biz-field"><span>Prezzo pagato per tutto il lotto €</span><input required inputMode="decimal" value={form.total} onChange={(e) => setForm({ ...form, total: e.target.value })} /></label>
          <label className="biz-field"><span>Venditore</span><input required value={form.seller} onChange={(e) => setForm({ ...form, seller: e.target.value })} /></label>
          <label className="biz-field">
            <span>È un</span>
            <select value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as 'privato' | 'azienda' })}>
              <option value="privato">Privato</option>
              <option value="azienda">Azienda</option>
            </select>
          </label>
          {form.kind === 'privato' && (
            <label className="biz-field"><span>Documento del venditore (salvato cifrato)</span><input value={form.doc} placeholder="Tipo e numero" onChange={(e) => setForm({ ...form, doc: e.target.value })} /></label>
          )}
          <label className="biz-field"><span>Pagamento</span><select value={form.pay} onChange={(e) => setForm({ ...form, pay: e.target.value })}>
            <option value="contanti">Contanti</option><option value="bonifico">Bonifico</option><option value="carta">Carta</option><option value="permuta">Permuta</option>
          </select></label>
          <button className="button primary">Registra l'acquisto</button>
        </form>
      )}
    </section>
  )
}
