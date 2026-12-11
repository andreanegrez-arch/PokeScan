// Help: "Segnala un problema" (to Cardoscope), "Apri una contestazione"
// (a dispute with a customer, guided by kind) and "Lista contestazioni".
import { useEffect, useState, type FormEvent } from 'react'
import { CHANNEL_LABEL, DISPUTE_STATUS_LABEL, ops, day, eur, type Dispute, type DisputeKind, type Order } from '../businessOps'
import { BizShell, Notice, errorText } from '../components/BizShell'
import { navigate, paths, useTitle } from '../router'

const OUTCOME_LABEL: Record<string, string> = {
  rimborso_totale: 'Rimborso totale', rimborso_parziale: 'Rimborso parziale', reso: 'Reso con rimborso', sostituzione: 'Sostituzione', nessun_rimborso: 'Nessun rimborso dovuto', annullato: 'Ordine annullato',
}

export function BizHelpPage({ tab, order }: { tab: string; order: string | null }) {
  useTitle('Help')
  const [kinds, setKinds] = useState<Awaited<ReturnType<typeof ops.helpKinds>> | null>(null)
  useEffect(() => {
    ops.helpKinds().then(setKinds).catch(() => undefined)
  }, [])
  const tabs = [
    { id: 'segnala', label: 'Segnala un problema' },
    { id: 'contestazione', label: 'Apri una contestazione' },
    { id: 'lista', label: 'Lista contestazioni' },
  ]
  return (
    <BizShell section="help" title="Help">
      <div className="bx-tabs" role="tablist">
        {tabs.map((t) => (
          <button key={t.id} type="button" role="tab" aria-selected={tab === t.id} onClick={() => navigate(paths.bizHelp(t.id))}>{t.label}</button>
        ))}
      </div>
      {kinds && tab === 'segnala' && <Report categories={kinds.tickets} />}
      {kinds && tab === 'contestazione' && <OpenDispute kinds={kinds.disputes} orderId={order} />}
      {kinds && tab === 'lista' && <DisputeList outcomes={kinds.outcomes} />}
    </BizShell>
  )
}

function Report({ categories }: { categories: Record<string, string> }) {
  const [form, setForm] = useState({ category: 'scansione', subject: '', body: '' })
  const [sent, setSent] = useState<string | null>(null)
  const [error, setError] = useState('')
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    try {
      const t = await ops.openTicket({ ...form, context: { screen: document.referrer ? new URL(document.referrer).pathname : 'help' } })
      setSent(t.number)
      setForm({ ...form, subject: '', body: '' })
    } catch (err) {
      setError(errorText(err))
    }
  }
  return (
    <form className="bx-card" onSubmit={submit}>
      <h2>Segnala un problema a Cardoscope</h2>
      {sent && <Notice text={`Segnalazione ${sent} inviata. Ti rispondiamo via email.`} tone="ok" onClose={() => setSent(null)} />}
      {error && <Notice text={error} tone="error" onClose={() => setError('')} />}
      <fieldset className="bx-choices">
        <legend>Di cosa si tratta</legend>
        {Object.entries(categories).map(([id, label]) => (
          <label key={id} className={form.category === id ? 'bx-choice on' : 'bx-choice'}>
            <input type="radio" name="category" value={id} checked={form.category === id} onChange={() => setForm({ ...form, category: id })} />
            {label}
          </label>
        ))}
      </fieldset>
      <label className="biz-field"><span>In breve</span><input required maxLength={120} value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} /></label>
      <label className="biz-field"><span>Cosa è successo</span><textarea required rows={5} value={form.body} placeholder="Cosa stavi facendo, cosa ti aspettavi, cosa è successo invece." onChange={(e) => setForm({ ...form, body: e.target.value })} /></label>
      <button className="button primary">Invia la segnalazione</button>
    </form>
  )
}

function OpenDispute({ kinds, orderId }: { kinds: Record<string, DisputeKind>; orderId: string | null }) {
  const [orders, setOrders] = useState<Order[]>([])
  const [order, setOrder] = useState<string>(orderId ?? '')
  const [kind, setKind] = useState<string>('')
  const [description, setDescription] = useState('')
  const [error, setError] = useState('')
  useEffect(() => {
    ops.orders({}).then((r) => setOrders(r.orders)).catch(() => undefined)
  }, [])
  const selected = orders.find((o) => o.id === order)
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    try {
      const d = await ops.openDispute({ kind, order_id: order || undefined, description })
      navigate(paths.bizHelp('lista') + `&id=${d.id}`)
    } catch (err) {
      setError(errorText(err))
    }
  }
  return (
    <form className="bx-card" onSubmit={submit}>
      <h2>Apri una contestazione</h2>
      {error && <Notice text={error} tone="error" onClose={() => setError('')} />}
      <label className="biz-field">
        <span>1. Ordine</span>
        <select value={order} onChange={(e) => setOrder(e.target.value)}>
          <option value="">Nessun ordine (contestazione generica)</option>
          {orders.map((o) => <option key={o.id} value={o.id}>{o.number} · {CHANNEL_LABEL[o.channel]} · {o.buyer_name ?? 'banco'} · {eur(o.total)}</option>)}
        </select>
      </label>
      <p className="biz-field"><span>2. Cosa è successo</span></p>
      <div className="bx-choices">
        {Object.entries(kinds).map(([id, k]) => {
          const disabled = id === 'reso_ripensamento' && selected?.channel === 'banco'
          return (
            <button key={id} type="button" disabled={disabled} className={kind === id ? 'bx-choice on' : 'bx-choice'} aria-pressed={kind === id} onClick={() => setKind(id)}>
              <strong>{k.label}</strong>
              <span>{selected && k.platforms[selected.channel] ? `Su ${CHANNEL_LABEL[selected.channel]}: ${k.platforms[selected.channel]}` : `Di solito la apre: ${k.opened_by}`}</span>
            </button>
          )
        })}
      </div>
      {kind && (
        <div className="bx-guide">
          <div><h3>Prepara</h3><ul>{kinds[kind].evidence.map((x) => <li key={x}>{x}</li>)}</ul></div>
          <div><h3>Di solito si risolve con</h3><ul>{kinds[kind].solutions.map((x) => <li key={x}>{x}</li>)}</ul></div>
          {kinds[kind].note && <p className="bx-channel-note">{kinds[kind].note}</p>}
        </div>
      )}
      <label className="biz-field"><span>3. Dettagli</span><textarea rows={4} value={description} onChange={(e) => setDescription(e.target.value)} /></label>
      <button className="button primary" disabled={!kind}>Apri la contestazione</button>
    </form>
  )
}

function DisputeList({ outcomes }: { outcomes: string[] }) {
  const [only, setOnly] = useState<'aperte' | undefined>('aperte')
  const [list, setList] = useState<Dispute[]>([])
  const id = new URLSearchParams(window.location.search).get('id')
  useEffect(() => {
    ops.disputes(only).then((r) => setList(r.disputes)).catch(() => undefined)
  }, [only, id])
  return (
    <div className="bx-split">
      <section className="bx-card">
        <div className="bx-tabs" role="tablist">
          <button type="button" role="tab" aria-selected={only === 'aperte'} onClick={() => setOnly('aperte')}>Aperte</button>
          <button type="button" role="tab" aria-selected={only === undefined} onClick={() => setOnly(undefined)}>Tutte</button>
        </div>
        <ul className="bx-orders">
          {list.map((d) => (
            <li key={d.id}>
              <a href={paths.bizHelp('lista') + `&id=${d.id}`} aria-current={id === d.id ? 'true' : undefined}>
                <span className="bx-channel-head"><strong>{d.number}</strong><span className={d.overdue ? 'bx-badge bad' : 'bx-badge'}>{d.overdue ? 'In ritardo' : DISPUTE_STATUS_LABEL[d.status]}</span></span>
                <span>{d.kind_label}</span>
                <span className="muted small">{CHANNEL_LABEL[d.channel]}{d.order ? ` · ${d.order.number}` : ''} · {day(d.created_at)}</span>
              </a>
            </li>
          ))}
          {list.length === 0 && <li className="bx-empty">Nessuna contestazione.</li>}
        </ul>
      </section>
      {id && <DisputeDetail id={id} outcomes={outcomes} />}
    </div>
  )
}

function DisputeDetail({ id, outcomes }: { id: string; outcomes: string[] }) {
  const [d, setD] = useState<Dispute | null>(null)
  const [note, setNote] = useState('')
  const [outcome, setOutcome] = useState('rimborso_parziale')
  const [amount, setAmount] = useState('')
  const [restock, setRestock] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    ops.dispute(id).then(setD).catch((e) => setError(errorText(e)))
  }, [id])
  if (!d) return error ? <Notice text={error} tone="error" /> : null
  const act = async (body: Parameters<typeof ops.disputeAction>[1]) => {
    try {
      setD(await ops.disputeAction(d.id, body))
      setNote('')
      setError('')
    } catch (e) {
      setError(errorText(e))
    }
  }
  const open = d.status !== 'chiusa' && d.status !== 'risolta'
  return (
    <article className="bx-card">
      <header className="bx-channel-head">
        <h2>{d.number} · {d.kind_label}</h2>
        <span className="bx-badge">{DISPUTE_STATUS_LABEL[d.status]}</span>
      </header>
      {error && <Notice text={error} tone="error" onClose={() => setError('')} />}
      <p className="muted">
        {CHANNEL_LABEL[d.channel]}{d.guide.platform_name ? ` (${d.guide.platform_name})` : ''}
        {d.order && <> · ordine <a href={paths.bizOrders(d.order.id)}>{d.order.number}</a>, {eur(d.order.total)}</>}
        {d.due_at && open && <> · prossimo passo entro il {day(d.due_at)}</>}
      </p>
      {d.platform_state && <p className="muted small">Stato sulla piattaforma: {d.platform_state}. Le risposte al cliente si danno sulla piattaforma.</p>}
      <div className="bx-guide">
        <div><h3>Prepara</h3><ul>{d.guide.evidence.map((x) => <li key={x}>{x}</li>)}</ul></div>
        <div><h3>Soluzioni</h3><ul>{d.guide.solutions.map((x) => <li key={x}>{x}</li>)}</ul></div>
      </div>
      <ol className="bx-timeline">
        {d.notes?.map((n, i) => <li key={i}><strong>{n.kind}</strong> {n.body} <span className="muted small">· {day(n.at, true)}</span></li>)}
      </ol>
      {open && (
        <>
          <label className="biz-field"><span>Nota</span><textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} /></label>
          <div className="bx-row">
            <button type="button" className="button" disabled={!note} onClick={() => act({ action: 'nota', note })}>Aggiungi nota</button>
            <button type="button" className="button" onClick={() => act({ action: 'attesa_cliente', note })}>Aspetto il cliente</button>
            <button type="button" className="button" onClick={() => act({ action: 'piattaforma', note })}>Passata alla piattaforma</button>
          </div>
          <fieldset className="bx-fieldset">
            <legend>Chiudi con un esito</legend>
            <div className="bx-row">
              <label className="biz-field"><span>Esito</span><select value={outcome} onChange={(e) => setOutcome(e.target.value)}>{outcomes.map((o) => <option key={o} value={o}>{OUTCOME_LABEL[o] ?? o}</option>)}</select></label>
              {outcome === 'rimborso_parziale' && <label className="biz-field small"><span>Importo €</span><input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></label>}
              {outcome === 'reso' && <label className="bx-toggle"><input type="checkbox" checked={restock} onChange={(e) => setRestock(e.target.checked)} /> Rimetti le carte in magazzino</label>}
              <button type="button" className="button primary" onClick={() => act({ action: 'risolvi', outcome, amount: amount ? parseFloat(amount.replace(',', '.')) : undefined, restock, note })}>Registra l'esito</button>
            </div>
          </fieldset>
        </>
      )}
      {d.status === 'risolta' && <button type="button" className="button" onClick={() => act({ action: 'chiudi' })}>Chiudi la pratica</button>}
    </article>
  )
}
