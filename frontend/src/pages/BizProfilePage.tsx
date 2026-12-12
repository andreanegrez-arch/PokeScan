// Profilo: the company (ragione sociale, P.IVA, regime IVA), the plan, the
// connected platforms and the shop's own management database (gestionale).
import { useEffect, useState, type FormEvent } from 'react'
import { useBusiness } from '../business'
import { ops, day, eur, type CardTraderReport, type ChannelInfo, type Company, type Connector, type Mapping, type Platform } from '../businessOps'
import { BizShell, Notice, errorText } from '../components/BizShell'
import { useTitle } from '../router'

const FIELDS: { key: keyof Company; label: string; wide?: boolean }[] = [
  { key: 'legal_name', label: 'Ragione sociale', wide: true },
  { key: 'vat_number', label: 'Partita IVA' },
  { key: 'tax_code', label: 'Codice fiscale' },
  { key: 'address', label: 'Indirizzo', wide: true },
  { key: 'postcode', label: 'CAP' },
  { key: 'city', label: 'Città' },
  { key: 'province', label: 'Provincia' },
  { key: 'pec', label: 'PEC' },
  { key: 'sdi_code', label: 'Codice destinatario (SDI)' },
]

export function BizProfilePage() {
  useTitle('Profilo del negozio')
  const business = useBusiness()
  const owner = business.status === 'member' && business.shop.role === 'owner'
  const params = new URLSearchParams(window.location.search)
  const [notice, setNotice] = useState<{ text: string; tone: 'ok' | 'error' } | null>(
    params.get('collegato') ? { text: 'Collegamento riuscito.', tone: 'ok' } : params.get('errore') ? { text: params.get('errore')!, tone: 'error' } : null,
  )
  return (
    <BizShell section="profilo" title="Profilo">
      {notice && <Notice text={notice.text} tone={notice.tone} onClose={() => setNotice(null)} />}
      <CompanyForm owner={owner} onDone={setNotice} />
      <Channels owner={owner} onDone={setNotice} />
      <Gestionale owner={owner} onDone={setNotice} />
    </BizShell>
  )
}

type Done = (n: { text: string; tone: 'ok' | 'error' }) => void

function CompanyForm({ owner, onDone }: { owner: boolean; onDone: Done }) {
  const [company, setCompany] = useState<Company | null>(null)
  useEffect(() => {
    ops.company().then(setCompany).catch((e) => onDone({ text: errorText(e), tone: 'error' }))
  }, [onDone])
  if (!company) return null
  const save = async (event: FormEvent) => {
    event.preventDefault()
    try {
      setCompany(await ops.saveCompany(company))
      onDone({ text: 'Dati dell\'azienda salvati.', tone: 'ok' })
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    }
  }
  return (
    <form className="bx-card" onSubmit={save}>
      <h2>Azienda</h2>
      <p className="muted">Compaiono nei documenti scritti nel gestionale e servono per i canali di vendita.</p>
      <div className="bx-form-grid">
        {FIELDS.map((f) => (
          <label key={f.key} className={f.wide ? 'biz-field wide' : 'biz-field'}>
            <span>{f.label}</span>
            <input value={(company[f.key] as string | null) ?? ''} disabled={!owner} onChange={(e) => setCompany({ ...company, [f.key]: e.target.value })} />
          </label>
        ))}
        <label className="biz-field">
          <span>Regime IVA delle vendite</span>
          <select value={company.vat_regime} disabled={!owner} onChange={(e) => setCompany({ ...company, vat_regime: e.target.value as Company['vat_regime'] })}>
            <option value="margine">Regime del margine (carte usate da privati)</option>
            <option value="ordinario">Ordinario</option>
            <option value="forfettario">Forfettario</option>
          </select>
        </label>
      </div>
      {owner && <button className="button primary">Salva</button>}
    </form>
  )
}

function Channels({ owner, onDone }: { owner: boolean; onDone: Done }) {
  const [channels, setChannels] = useState<ChannelInfo[]>([])
  const [webhook, setWebhook] = useState('')
  const [token, setToken] = useState('')
  const load = () => ops.channels().then((r) => setChannels(r.channels)).catch(() => undefined)
  useEffect(() => {
    load()
  }, [])
  const act = async (fn: () => Promise<unknown>, ok: string) => {
    try {
      await fn()
      onDone({ text: ok, tone: 'ok' })
      load()
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    }
  }
  const signIn = async (platform: Platform) => {
    try {
      window.location.href = (await ops.connectUrl(platform)).url
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    }
  }
  return (
    <section className="bx-card">
      <h2>Collegamenti</h2>
      <p className="muted">Ogni piattaforma si può provare "in simulazione": stesso funzionamento, senza account.</p>
      <ul className="bx-channels">
        {channels.map((c) => (
          <li key={c.platform} className={c.connected ? 'on' : undefined}>
            <div className="bx-channel-head">
              <strong>{c.name}</strong>
              <span className={c.connected ? 'bx-badge good' : 'bx-badge'}>
                {c.connected ? (c.connected.mode === 'simulazione' ? 'In simulazione' : 'Collegato') : 'Non collegato'}
              </span>
            </div>
            <p className="bx-channel-does">{c.does.join(' · ')}</p>
            {c.note && <p className="bx-channel-note">{c.note}</p>}
            {c.connected?.last_error && <p className="bx-channel-error">{c.connected.last_error}</p>}
            {c.connected?.last_sync_at && <p className="muted small">Ultima lettura: {day(c.connected.last_sync_at, true)}</p>}
            {c.platform === 'cardtrader' && c.connected && <CardTraderTools owner={owner} onDone={onDone} reload={load} />}
            {owner && (
              <div className="bx-row">
                {c.connected ? (
                  <button type="button" className="button" onClick={() => act(() => ops.disconnect(c.platform), `${c.name} scollegato.`)}>
                    Scollega
                  </button>
                ) : (
                  <>
                    {c.connect === 'oauth' && (
                      <button type="button" className="button primary" disabled={!c.live_available} title={c.live_available ? undefined : 'Le chiavi dell\'app non sono ancora sul server'}
                        onClick={() => signIn(c.platform)}>
                        Accedi con {c.name}
                      </button>
                    )}
                    {c.connect === 'file' && (
                      <button type="button" className="button primary" onClick={() => act(() => ops.connectSimple(c.platform, {}), 'Cardmarket attivo: carica gli ordini da Vendite.')}>
                        Usa i file
                      </button>
                    )}
                    {c.connect === 'token' && (
                      <form className="bx-row" onSubmit={(e) => { e.preventDefault(); act(async () => { await ops.connectSimple(c.platform, { token }); setToken('') }, `${c.name} collegato.`) }}>
                        <label className="biz-field grow">
                          <span>Token API del tuo account {c.name}</span>
                          <input type="password" autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)} placeholder="Profilo › Impostazioni › API" />
                        </label>
                        <button className="button primary" disabled={!token.trim()}>Collega</button>
                      </form>
                    )}
                    {c.connect === 'webhook' && (
                      <form className="bx-row" onSubmit={(e) => { e.preventDefault(); act(() => ops.connectSimple('discord', { webhook_url: webhook }), 'Discord collegato.') }}>
                        <label className="biz-field grow">
                          <span>URL del webhook del canale</span>
                          <input value={webhook} onChange={(e) => setWebhook(e.target.value)} placeholder="https://discord.com/api/webhooks/…" />
                        </label>
                        <button className="button primary">Collega</button>
                      </form>
                    )}
                    <button type="button" className="button" onClick={() => act(() => ops.connectSimple(c.platform, { mode: 'simulazione' }), `${c.name} in simulazione.`)}>
                      Prova in simulazione
                    </button>
                  </>
                )}
              </div>
            )}
          </li>
        ))}
      </ul>
    </section>
  )
}

/** CardTrader connected: orders, publish from stock, import of the stock, printable report. */
function CardTraderTools({ owner, onDone, reload }: { owner: boolean; onDone: Done; reload: () => void }) {
  const firstOfMonth = new Date().toISOString().slice(0, 8) + '01'
  const [from, setFrom] = useState(firstOfMonth)
  const [to, setTo] = useState(new Date().toISOString().slice(0, 10))
  const [report, setReport] = useState<CardTraderReport | null>(null)
  const [busy, setBusy] = useState(false)
  const run = async (fn: () => Promise<string>) => {
    setBusy(true)
    try {
      onDone({ text: await fn(), tone: 'ok' })
      reload()
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="bx-ct">
      <div className="bx-row">
        <button type="button" className="button" disabled={busy} onClick={() => run(async () => {
          const r = await ops.ctSync()
          return `CardTrader: ${r.orders.new} ordini nuovi, ${r.orders.updated} aggiornati.`
        })}>
          Leggi gli ordini
        </button>
        {owner && (
          <>
            <button type="button" className="button" disabled={busy} onClick={() => run(async () => {
              const r = await ops.ctPublish()
              const skipped = r.skipped.length ? ` ${r.skipped.length} saltati (${r.skipped.slice(0, 3).map((x) => `${x.sku}: ${x.reason}`).join('; ')}${r.skipped.length > 3 ? '…' : ''}).` : ''
              return `Pubblicati ${r.published}, aggiornati ${r.updated}.${skipped}`
            })}>
              Pubblica dal magazzino
            </button>
            <button type="button" className="button" disabled={busy} onClick={() => {
              if (window.confirm('Importare lo stock di CardTrader? Dove CardTrader ha più copie di Cardoscope, la differenza viene caricata in magazzino (costo 0); le copie che hai già non vengono tolte.')) {
                void run(async () => {
                  const r = await ops.ctImport()
                  return `Letti ${r.read} prodotti: ${r.linked} collegati, ${r.added_copies} copie aggiunte, ${r.skipped} saltati (carte non nel catalogo o gradate).`
                })
              }
            }}>
              Importa lo stock
            </button>
          </>
        )}
      </div>
      <form className="bx-row" onSubmit={(e) => { e.preventDefault(); void ops.ctReport(from, to).then(setReport).catch((err) => onDone({ text: errorText(err), tone: 'error' })) }}>
        <label className="biz-field"><span>Dal</span><input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="biz-field"><span>Al</span><input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></label>
        <button className="button">Report dell'account</button>
      </form>
      {report && (
        <div className="bx-print-area">
          <h3>Report CardTrader{report.account ? ` · ${report.account}` : ''}</h3>
          <p className="muted small">Dal {day(report.from)} al {day(report.to - 1)}</p>
          <table className="bx-table">
            <tbody>
              <tr><th>Ordini</th><td>{report.orders}{Object.keys(report.by_status).length > 0 && ` (${Object.entries(report.by_status).map(([k, v]) => `${k} ${v}`).join(', ')})`}</td></tr>
              <tr><th>Venduto (merce)</th><td>{eur(report.goods)}</td></tr>
              <tr><th>Spedizioni pagate dai clienti</th><td>{eur(report.shipping)}</td></tr>
              <tr><th>Commissioni CardTrader</th><td>{eur(report.fees)}</td></tr>
              <tr><th>Rimborsi</th><td>{eur(report.refunded)}</td></tr>
              <tr><th>Netto</th><td><strong>{eur(report.net)}</strong></td></tr>
              <tr><th>In vendita ora</th><td>{report.listings.products} prodotti, {report.listings.copies} copie, {eur(report.listings.value)}</td></tr>
            </tbody>
          </table>
          {report.top.length > 0 && (
            <>
              <h4>Più vendute</h4>
              <ol>
                {report.top.map((t) => <li key={t.title}>{t.title} · {t.qty} · {eur(t.total)}</li>)}
              </ol>
            </>
          )}
          <button type="button" className="button bx-no-print" onClick={() => window.print()}>Stampa</button>
        </div>
      )}
    </div>
  )
}

const ENTITIES: { key: 'articoli' | 'movimenti' | 'documenti' | 'righe'; label: string }[] = [
  { key: 'articoli', label: 'Articoli' },
  { key: 'movimenti', label: 'Movimenti di magazzino' },
  { key: 'documenti', label: 'Documenti (vendite, acquisti, note di credito)' },
  { key: 'righe', label: 'Righe dei documenti' },
]

function Gestionale({ owner, onDone }: { owner: boolean; onDone: Done }) {
  const [list, setList] = useState<Connector[]>([])
  const [model, setModel] = useState<Record<string, { required: string[]; fields: string[] }>>({})
  const [form, setForm] = useState({ kind: 'pgsql', host: '', port: '5432', dbname: '', username: '', password: '', sslmode: 'require' })
  const [draft, setDraft] = useState<{ id: string; mapping: Mapping; tables: Record<string, string[]>; missing: Record<string, string[]> } | null>(null)
  const [diff, setDiff] = useState<{ sku: string; name: string; cardoscope: number; gestionale: number | null }[] | null>(null)
  const [busy, setBusy] = useState(false)
  const load = () => ops.connectors().then((r) => { setList(r.connectors); setModel(r.model) }).catch(() => undefined)
  useEffect(() => {
    load()
  }, [])

  const connect = async (event: FormEvent) => {
    event.preventDefault()
    setBusy(true)
    try {
      const r = await ops.saveConnector({ ...form, port: Number(form.port) })
      setDraft({ id: r.connector.id, mapping: r.proposal.mapping, tables: r.tables, missing: r.proposal.missing })
      setForm({ ...form, password: '' })
      onDone({ text: `Collegato: ${Object.keys(r.tables).length} tabelle lette. Controlla la mappatura proposta e attivala.`, tone: 'ok' })
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    } finally {
      setBusy(false)
    }
  }
  const activate = async () => {
    if (!draft) return
    try {
      await ops.activateConnector(draft.id, draft.mapping)
      setDraft(null)
      onDone({ text: 'Sincronizzazione attiva: da ora acquisti, vendite e rimborsi vanno nel gestionale appena succedono.', tone: 'ok' })
      load()
    } catch (e) {
      onDone({ text: errorText(e), tone: 'error' })
    }
  }
  const setEntity = (key: string, patch: Partial<{ table: string; columns: Record<string, string> }>) => {
    if (!draft) return
    const current = draft.mapping[key as 'articoli'] ?? { table: '', columns: {} }
    setDraft({ ...draft, mapping: { ...draft.mapping, [key]: { ...current, ...patch } } })
  }

  return (
    <section className="bx-card">
      <h2>Gestionale</h2>
      <p className="muted">
        Collega il database del tuo gestionale (PostgreSQL o MySQL/MariaDB). Cardoscope ci scrive articoli, movimenti e documenti in tempo reale; se il
        database non risponde le modifiche aspettano in coda e partono appena torna. Usa un utente con i soli permessi sulle tabelle da scrivere.
      </p>
      {list.map((c) => (
        <div key={c.id} className="bx-connector">
          <div className="bx-channel-head">
            <strong>{c.label}</strong>
            <span className={c.active ? (c.queue.dead ? 'bx-badge bad' : 'bx-badge good') : 'bx-badge'}>{c.active ? (c.queue.dead ? 'Fermo: da controllare' : 'Attivo') : 'Da attivare'}</span>
          </div>
          <p className="muted small">
            {c.kind === 'mysql' ? 'MySQL' : 'PostgreSQL'} · {c.host}:{c.port}/{c.dbname} · utente {c.username} · password impostata
          </p>
          <div className="bx-kpis small">
            <span>In coda: <strong>{c.queue.pending}</strong></span>
            <span>Scritte: <strong>{c.queue.sent}</strong></span>
            <span>Ritardo medio: <strong>{c.queue.avg_latency_ms === null ? '–' : `${c.queue.avg_latency_ms} ms`}</strong></span>
            <span>Ultimo contatto: <strong>{day(c.last_ok_at, true)}</strong></span>
          </div>
          {c.last_error && <p className="bx-channel-error">{c.last_error}</p>}
          <div className="bx-row">
            <button type="button" className="button" onClick={async () => setDiff((await ops.reconcile(c.id)).differences)}>Confronta le giacenze</button>
            {owner && c.queue.pending + c.queue.dead > 0 && (
              <button type="button" className="button" onClick={async () => { await ops.retryConnector(c.id); load() }}>Riprova adesso</button>
            )}
            {owner && <button type="button" className="button" onClick={async () => { await ops.removeConnector(c.id); load() }}>Scollega</button>}
          </div>
          {diff && (diff.length === 0 ? <p className="bx-ok">Le giacenze coincidono.</p> : (
            <table className="biz-table">
              <thead><tr><th>Articolo</th><th>Cardoscope</th><th>Gestionale</th></tr></thead>
              <tbody>{diff.map((d) => <tr key={d.sku}><th>{d.name}<br /><span className="muted small">{d.sku}</span></th><td>{d.cardoscope}</td><td>{d.gestionale ?? 'manca'}</td></tr>)}</tbody>
            </table>
          ))}
        </div>
      ))}
      {owner && !draft && (
        <form className="bx-form-grid" onSubmit={connect}>
          <label className="biz-field">
            <span>Database</span>
            <select value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value, port: e.target.value === 'mysql' ? '3306' : '5432' })}>
              <option value="pgsql">PostgreSQL</option>
              <option value="mysql">MySQL / MariaDB</option>
            </select>
          </label>
          <label className="biz-field"><span>Indirizzo (host)</span><input required value={form.host} onChange={(e) => setForm({ ...form, host: e.target.value })} /></label>
          <label className="biz-field"><span>Porta</span><input required inputMode="numeric" value={form.port} onChange={(e) => setForm({ ...form, port: e.target.value })} /></label>
          <label className="biz-field"><span>Nome del database</span><input required value={form.dbname} onChange={(e) => setForm({ ...form, dbname: e.target.value })} /></label>
          <label className="biz-field"><span>Utente</span><input required autoComplete="off" value={form.username} onChange={(e) => setForm({ ...form, username: e.target.value })} /></label>
          <label className="biz-field"><span>Password</span><input required type="password" autoComplete="new-password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} /></label>
          {form.kind === 'pgsql' && (
            <label className="biz-field">
              <span>Connessione cifrata</span>
              <select value={form.sslmode} onChange={(e) => setForm({ ...form, sslmode: e.target.value })}>
                <option value="require">Obbligatoria</option>
                <option value="verify-full">Obbligatoria, con verifica del certificato</option>
                <option value="prefer">Se disponibile</option>
              </select>
            </label>
          )}
          <button className="button primary" disabled={busy}>{busy ? 'Collegamento…' : 'Collega e leggi la struttura'}</button>
        </form>
      )}
      {draft && (
        <div className="bx-mapping">
          <h3>Dove scrive Cardoscope</h3>
          <p className="muted">Proposta fatta dai nomi di tabelle e colonne. I campi in grassetto sono obbligatori.</p>
          {ENTITIES.map(({ key, label }) => {
            const entity = draft.mapping[key]
            const columns = entity ? draft.tables[entity.table] ?? [] : []
            return (
              <fieldset key={key} className="bx-fieldset">
                <legend>{label}</legend>
                <label className="biz-field">
                  <span>Tabella</span>
                  <select value={entity?.table ?? ''} onChange={(e) => setEntity(key, { table: e.target.value, columns: {} })}>
                    <option value="">Non scrivere</option>
                    {Object.keys(draft.tables).map((t) => <option key={t} value={t}>{t}</option>)}
                  </select>
                </label>
                {entity && (model[key]?.fields ?? []).map((field) => (
                  <label key={field} className="biz-field">
                    <span className={model[key].required.includes(field) ? 'strong' : undefined}>{field.replace('_', ' ')}</span>
                    <select value={entity.columns[field] ?? ''} onChange={(e) => setEntity(key, { columns: { ...entity.columns, [field]: e.target.value } })}>
                      <option value="">–</option>
                      {columns.map((c) => <option key={c} value={c}>{c}</option>)}
                    </select>
                  </label>
                ))}
                {draft.missing[key] && <p className="bx-channel-error">Da completare: {draft.missing[key].join(', ')}</p>}
              </fieldset>
            )
          })}
          <div className="bx-row">
            <button type="button" className="button primary" onClick={activate}>Attiva la sincronizzazione</button>
            <button type="button" className="button" onClick={() => setDraft(null)}>Annulla</button>
          </div>
        </div>
      )}
    </section>
  )
}
