// Vendite: revenue, margin and fees per channel, a counter sale in a few
// taps, eBay and Cardmarket orders in, and the way to the social studio.
import { useEffect, useMemo, useState, type FormEvent } from 'react'
import { CHANNEL_LABEL, ops, eur, type Product, type Report } from '../businessOps'
import { BizShell, Kpi, Notice, errorText } from '../components/BizShell'
import { paths, useTitle } from '../router'

const PERIODS = [
  { id: 'oggi', label: 'Oggi', from: () => new Date(new Date().setHours(0, 0, 0, 0)) },
  { id: 'mese', label: 'Questo mese', from: () => new Date(new Date().getFullYear(), new Date().getMonth(), 1) },
  { id: 'anno', label: "Quest'anno", from: () => new Date(new Date().getFullYear(), 0, 1) },
]

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

export function BizSalesPage() {
  useTitle('Vendite')
  const [period, setPeriod] = useState('mese')
  const [report, setReport] = useState<Report | null>(null)
  const [notice, setNotice] = useState<{ text: string; tone: 'ok' | 'error' } | null>(null)
  const load = () => {
    const p = PERIODS.find((x) => x.id === period)!
    ops.report(iso(p.from()), iso(new Date())).then(setReport).catch((e) => setNotice({ text: errorText(e), tone: 'error' }))
  }
  useEffect(load, [period])

  return (
    <BizShell section="vendite" title="Vendite" actions={<a className="button primary" href={paths.bizSocial}>Promuovi sui social</a>}>
      {notice && <Notice text={notice.text} tone={notice.tone} onClose={() => setNotice(null)} />}
      <div className="bx-tabs" role="tablist" aria-label="Periodo">
        {PERIODS.map((p) => (
          <button key={p.id} type="button" role="tab" aria-selected={period === p.id} onClick={() => setPeriod(p.id)}>{p.label}</button>
        ))}
      </div>
      {report && (
        <>
          <div className="bx-kpis">
            <Kpi label="Incasso" value={eur(report.totals.revenue)} tone="gold" />
            <Kpi label="Margine dopo commissioni e rimborsi" value={eur(report.totals.margin)} tone={report.totals.margin >= 0 ? 'good' : 'bad'} />
            <Kpi label="Ordini" value={String(report.totals.orders)} />
            <Kpi label="Carte vendute" value={String(report.totals.cards)} />
          </div>
          {report.channels.length > 0 ? (
            <div className="biz-table-wrap">
              <table className="biz-table">
                <thead>
                  <tr><th>Canale</th><th>Ordini</th><th>Incasso</th><th>Costo carte</th><th>Commissioni</th><th>Rimborsi</th><th>Margine</th></tr>
                </thead>
                <tbody>
                  {report.channels.map((c) => (
                    <tr key={c.channel}>
                      <th>{CHANNEL_LABEL[c.channel]}</th><td>{c.orders}</td><td>{eur(c.revenue)}</td><td>{eur(c.cost)}</td><td>{eur(c.fees)}</td><td>{eur(c.refunded)}</td><td><strong>{eur(c.margin)}</strong></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className="bx-empty">Nessuna vendita nel periodo.</p>
          )}
          <p className="muted small">
            Base del regime del margine nel periodo (vendite nette meno costo d'acquisto): <strong>{eur(report.totals.margin_base)}</strong>. Da passare al commercialista.
          </p>
        </>
      )}
      <div className="bx-two">
        <CounterSale onDone={(n) => { setNotice(n); load() }} />
        <Marketplaces onDone={(n) => { setNotice(n); load() }} />
      </div>
    </BizShell>
  )
}

type Done = (n: { text: string; tone: 'ok' | 'error' }) => void
type Line = { product: Product; qty: number; price: string }

function CounterSale({ onDone }: { onDone: Done }) {
  const [search, setSearch] = useState('')
  const [found, setFound] = useState<Product[]>([])
  const [lines, setLines] = useState<Line[]>([])
  useEffect(() => {
    if (search.trim().length < 2) {
      setFound([])
      return
    }
    const t = setTimeout(() => ops.products({ q: search.trim(), stock: 1, limit: 8 }).then((r) => setFound(r.products)).catch(() => undefined), 250)
    return () => clearTimeout(t)
  }, [search])
  const total = useMemo(() => lines.reduce((s, l) => s + l.qty * (parseFloat(l.price.replace(',', '.')) || 0), 0), [lines])
  const add = (p: Product) => {
    setLines((ls) => (ls.some((l) => l.product.id === p.id) ? ls : [...ls, { product: p, qty: 1, price: p.price === null ? '' : String(p.price).replace('.', ',') }]))
    setSearch('')
  }
  const submit = async (event: FormEvent) => {
    event.preventDefault()
    try {
      const order = await ops.sell({ channel: 'banco', lines: lines.map((l) => ({ product_id: l.product.id, qty: l.qty, unit_price: parseFloat(l.price.replace(',', '.')) || 0 })) })
      setLines([])
      onDone({ text: `Vendita ${order.number} registrata: ${eur(order.total)}. Magazzino e gestionale aggiornati.`, tone: 'ok' })
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    }
  }
  return (
    <form className="bx-card" onSubmit={submit}>
      <h2>Vendita al banco</h2>
      <label className="biz-field">
        <span>Cerca una carta in magazzino</span>
        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Nome, set o codice" />
      </label>
      {found.length > 0 && (
        <ul className="bx-picker">
          {found.map((p) => (
            <li key={p.id}>
              <button type="button" onClick={() => add(p)}>
                <span>{p.name} <span className="muted small">{p.set_code} {p.number} · {p.lang.toUpperCase()}</span></span>
                <span>{p.available} disp. · {eur(p.price)}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {lines.map((l, i) => (
        <div key={l.product.id} className="bx-line">
          <span className="grow">{l.product.name}</span>
          <label className="biz-field small"><span>Q.tà</span><input type="number" min={1} max={l.product.available} value={l.qty}
            onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, qty: Math.max(1, Number(e.target.value)) } : x)))} /></label>
          <label className="biz-field small"><span>Prezzo €</span><input inputMode="decimal" value={l.price}
            onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, price: e.target.value } : x)))} /></label>
          <button type="button" className="text-button" aria-label={`Togli ${l.product.name}`} onClick={() => setLines(lines.filter((_, j) => j !== i))}>×</button>
        </div>
      ))}
      {lines.length > 0 && (
        <div className="bx-row spread">
          <strong>Totale {eur(total)}</strong>
          <button className="button primary">Registra la vendita</button>
        </div>
      )}
    </form>
  )
}

function Marketplaces({ onDone }: { onDone: Done }) {
  const [busy, setBusy] = useState(false)
  const syncEbay = async () => {
    setBusy(true)
    try {
      const r = await ops.syncEbay()
      onDone({ text: `eBay: ${r.orders.new} ordini nuovi, ${r.orders.paid} pagati, ${r.disputes} nuove richieste o contestazioni.`, tone: 'ok' })
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    } finally {
      setBusy(false)
    }
  }
  const importFile = async (file: File | undefined) => {
    if (!file) return
    try {
      const r = await ops.importCardmarket(await file.text())
      onDone({ text: `Cardmarket: ${r.orders} ordini nel file, ${r.new} nuovi.`, tone: 'ok' })
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    }
  }
  return (
    <section className="bx-card">
      <h2>Ordini online</h2>
      <p className="muted">eBay si aggiorna da solo ogni 5 minuti; puoi leggerlo anche adesso.</p>
      <button type="button" className="button" disabled={busy} onClick={syncEbay}>{busy ? 'Lettura…' : 'Leggi ora gli ordini eBay'}</button>
      <p className="muted">
        Cardmarket non dà accesso API ai programmi di terzi: scarica il file degli ordini da Cardmarket e caricalo qui. Per mettere in vendita le carte usa
        l'esportazione "Cardmarket" di una sessione.
      </p>
      <label className="button">
        Carica il file degli ordini Cardmarket
        <input type="file" accept=".csv,text/csv" hidden onChange={(e) => importFile(e.target.files?.[0])} />
      </label>
    </section>
  )
}
