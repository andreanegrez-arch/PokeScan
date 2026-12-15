// Importa l'inventario (Business Pro, titolare): the shop's existing stock from
// its own file, recognised against the catalogue without scanning. Choose
// the file (or paste rows), check the preview and the columns, confirm; the
// stock is loaded in chunks with a progress bar, and the import can be undone.
import { useEffect, useRef, useState, type DragEvent } from 'react'
import { useBusiness } from '../business'
import {
  CONDITION_SHORT, ops, day, eur,
  type Category, type ImportField, type ImportListItem, type ImportOptions, type ImportOverride, type ImportPreview, type ImportSet,
  type ImportStatus, type ImportTally,
} from '../businessOps'
import { BizShell, Kpi, Notice, errorText } from '../components/BizShell'
import { paths, useTitle } from '../router'

const MAX_BYTES = 5_000_000

const STATUS_LABEL: Record<ImportStatus, string> = {
  carta: 'Riconosciuta', carta_dubbia: 'Da controllare', generico: 'Prodotto generico', saltata: 'Esclusa',
}
type Filter = 'tutte' | ImportStatus | 'graded' | 'corrette'
const FILTERS: { key: Filter; label: string }[] = [
  { key: 'tutte', label: 'Tutte' }, { key: 'carta_dubbia', label: 'Da controllare' }, { key: 'generico', label: 'Generiche' },
  { key: 'saltata', label: 'Escluse' }, { key: 'graded', label: 'Gradate' }, { key: 'corrette', label: 'Corrette a mano' }, { key: 'carta', label: 'Riconosciute' },
]
const PRODUCT_CATEGORIES: Category[] = ['sigillato', 'accessorio', 'altro']
const CONDITIONS: [string, string][] = [
  ['mint', 'Mint'], ['near_mint', 'Near Mint'], ['excellent', 'Excellent'], ['good', 'Good'],
  ['light_played', 'Light Played'], ['played', 'Played'], ['poor', 'Poor'],
]
const LANGS: [string, string][] = [['it', 'Italiano'], ['en', 'Inglese'], ['ja', 'Giapponese'], ['fr', 'Francese'], ['de', 'Tedesco'], ['es', 'Spagnolo']]

/** Where each kind of shop finds its file. */
const SOURCES: { title: string; how: string }[] = [
  { title: 'Il tuo foglio Excel', how: 'Caricalo così com’è (.xlsx). Basta una riga di titoli: nome, set, numero, quantità; prezzo, costo, condizione e lingua se li hai.' },
  { title: 'Google Fogli', how: 'File › Scarica › Microsoft Excel (.xlsx) oppure Valori separati da virgola (.csv). Oppure seleziona le righe e incollale qui sotto.' },
  { title: 'Cardmarket', how: 'Dal tuo stock: scarica il file dello stock (CSV). Le carte si riconoscono dall’id del prodotto, senza sbagli.' },
  { title: 'App di collezione', how: 'TCGplayer, Collectr, Dragon Shield e simili: usa la loro esportazione in CSV.' },
  { title: 'Gestionale', how: 'Danea Easyfatt e altri: esporta l’anagrafica articoli con la giacenza. Se la carta è scritta nella descrizione (“Charizard ex 199/165”), la leggo da lì.' },
  { title: 'Numbers o LibreOffice', how: 'Salva come .xlsx o .csv. I vecchi .xls e i .ods vanno prima salvati in uno di questi due formati.' },
]

export function BizImportPage() {
  useTitle('Importa l’inventario')
  const business = useBusiness()
  const shop = business.status === 'member' ? business.shop : null
  const [preview, setPreview] = useState<ImportPreview | null>(null)
  const [busy, setBusy] = useState<string | null>(null)
  const [notice, setNotice] = useState<{ text: string; tone: 'ok' | 'error' | 'info' } | null>(null)
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null)
  const [tally, setTally] = useState<ImportTally | null>(null)
  const [filter, setFilter] = useState<Filter>('tutte')

  // Opened with ?id=: an import made elsewhere (a backup loaded back from the archive).
  useEffect(() => {
    const id = new URLSearchParams(window.location.search).get('id')
    if (!id || !/^[0-9a-f]{24}$/.test(id)) return
    ops.importGet(id).then(setPreview, () => undefined)
  }, [])

  const fail = (e: unknown) => setNotice({ text: errorText(e), tone: 'error' })

  const upload = async (body: { file_name: string; content?: string; text?: string }) => {
    setBusy('Leggo il file e riconosco le carte…')
    setNotice(null)
    try {
      setPreview(await ops.importCreate(body))
      setFilter('tutte')
    } catch (e) {
      fail(e)
    } finally {
      setBusy(null)
    }
  }

  const change = async (body: Parameters<typeof ops.importUpdate>[1]) => {
    if (!preview) return
    setBusy('Aggiorno l’anteprima…')
    try {
      setPreview(await ops.importUpdate(preview.id, { ...body, filter }))
    } catch (e) {
      fail(e)
    } finally {
      setBusy(null)
    }
  }

  const confirm = async (p: ImportPreview) => {
    setNotice(null)
    setProgress({ done: p.applied, total: p.to_apply })
    try {
      for (;;) {
        const step = await ops.importConfirm(p.id)
        setProgress({ done: step.done, total: step.total })
        if (step.finished) {
          setTally(step.tally)
          setPreview(await ops.importGet(p.id))
          break
        }
      }
    } catch (e) {
      setNotice({ text: `${errorText(e)} Quello che è già entrato resta: premi di nuovo “Importa” per continuare da dove si è fermato.`, tone: 'error' })
    } finally {
      setProgress(null)
    }
  }

  const undo = async (id: string) => {
    if (!window.confirm('Annullare questo import? Le copie caricate escono dal magazzino (quelle già vendute restano vendute).')) return
    setBusy('Annullo l’import…')
    try {
      const r = await ops.importUndo(id)
      const sold = r.already_sold.reduce((n, s) => n + s.copies, 0)
      setNotice({
        text: `Import annullato: ${r.copies_taken_back} copie tolte, ${r.products_deleted} prodotti eliminati.` + (sold ? ` ${sold} copie erano già state vendute e restano vendute.` : ''),
        tone: 'ok',
      })
      setPreview(null)
      setTally(null)
    } catch (e) {
      fail(e)
    } finally {
      setBusy(null)
    }
  }

  const reset = () => {
    setPreview(null)
    setTally(null)
    setNotice(null)
  }

  return (
    <BizShell
      section="inventario"
      title="Importa l’inventario"
      actions={<a className="button secondary" href={paths.bizInventory}>Torna all’inventario</a>}
    >
      {notice && <Notice text={notice.text} tone={notice.tone} onClose={() => setNotice(null)} />}
      {shop && shop.plan !== 'pro' ? (
        <ProOnly />
      ) : shop && shop.role !== 'owner' ? (
        <section className="bx-card"><p>Solo il titolare può importare l’inventario: le quantità cambiano per tutto il negozio.</p></section>
      ) : progress ? (
        <Progress done={progress.done} total={progress.total} />
      ) : preview && (preview.status === 'importato' || tally) ? (
        <Done preview={preview} tally={tally ?? preview.result} onUndo={() => undo(preview.id)} onAnother={reset} />
      ) : preview ? (
        <Preview
          p={preview}
          busy={busy}
          filter={filter}
          onFilter={async (f) => { setFilter(f); setPreview(await ops.importGet(preview.id, f).catch((e) => { fail(e); return preview })) }}
          onChange={change}
          onConfirm={() => confirm(preview)}
          onCancel={reset}
        />
      ) : (
        <Choose busy={busy} onFile={upload} onError={(text) => setNotice({ text, tone: 'error' })} onOpen={async (id) => setPreview(await ops.importGet(id).catch((e) => { fail(e); return null }))} onUndo={undo} />
      )}
    </BizShell>
  )
}

function ProOnly() {
  return (
    <section className="bx-card imp-pro">
      <h2>Importa il tuo inventario con Business Pro</h2>
      <p>
        Hai già le carte in un foglio Excel, nello stock di Cardmarket, in un’app di collezione o nel gestionale?
        Con Business Pro le carichi in magazzino in un colpo solo: Cardoscope le riconosce dal file, senza scansionarle una a una,
        e ti mostra l’anteprima prima di caricarle.
      </p>
      <p className="muted">Con il piano gratuito le carte entrano in magazzino caricando le sessioni di scansione.</p>
      <p>Per attivare Business Pro scrivi a: <a href="mailto:info@cardoscope.app">info@cardoscope.app</a></p>
    </section>
  )
}

function Choose({ busy, onFile, onError, onOpen, onUndo }: {
  busy: string | null
  onFile: (body: { file_name: string; content?: string; text?: string }) => void
  onError: (text: string) => void
  onOpen: (id: string) => void
  onUndo: (id: string) => void
}) {
  const input = useRef<HTMLInputElement>(null)
  const [over, setOver] = useState(false)
  const [text, setText] = useState('')
  const [recent, setRecent] = useState<ImportListItem[]>([])
  useEffect(() => {
    ops.imports().then((r) => setRecent(r.imports)).catch(() => setRecent([]))
  }, [])

  const read = (file: File | undefined) => {
    if (!file) return
    if (file.size > MAX_BYTES) {
      onError('Il file è più grande di 5 MB: dividilo in due o togli le colonne che non servono (immagini, note lunghe).')
      return
    }
    const reader = new FileReader()
    reader.onload = () => {
      const url = String(reader.result)
      onFile({ file_name: file.name, content: url.slice(url.indexOf(',') + 1) })
    }
    reader.onerror = () => onError('Non riesco a leggere il file dal dispositivo: riprova.')
    reader.readAsDataURL(file)
  }
  const drop = (e: DragEvent) => {
    e.preventDefault()
    setOver(false)
    read(e.dataTransfer.files[0])
  }

  return (
    <>
      <section className="bx-card">
        <h2>Carica il file del tuo inventario</h2>
        <p className="muted">Le carte non vanno scansionate: le riconosco dal file. Prima di caricare qualsiasi cosa vedi l’anteprima.</p>
        <div
          className={over ? 'imp-drop over' : 'imp-drop'}
          onDragOver={(e) => { e.preventDefault(); setOver(true) }}
          onDragLeave={() => setOver(false)}
          onDrop={drop}
        >
          <p><strong>Trascina qui il file</strong> oppure</p>
          <button type="button" className="button primary" disabled={!!busy} onClick={() => input.current?.click()}>Scegli il file</button>
          <p className="muted small">Excel (.xlsx) o CSV, fino a 5 MB e 50.000 righe</p>
          <input ref={input} type="file" accept=".xlsx,.csv,.tsv,.txt,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" hidden onChange={(e) => read(e.target.files?.[0])} />
        </div>
        {busy && <p className="imp-busy" role="status">{busy}</p>}
        <details className="imp-paste">
          <summary>Oppure incolla le righe dal foglio</summary>
          <label className="biz-field">
            <span>Righe copiate, con la riga dei titoli</span>
            <textarea rows={6} value={text} onChange={(e) => setText(e.target.value)} placeholder={'Nome\tSet\tNumero\tQuantità\nCharizard ex\tOBF\t125\t2'} />
          </label>
          <button type="button" className="button" disabled={!text.trim() || !!busy} onClick={() => onFile({ file_name: 'Righe incollate', text })}>Leggi le righe</button>
        </details>
      </section>

      <section className="bx-card">
        <h2>Da dove prendere il file</h2>
        <ul className="imp-sources">
          {SOURCES.map((s) => (
            <li key={s.title}><strong>{s.title}</strong><span>{s.how}</span></li>
          ))}
        </ul>
      </section>

      {recent.length > 0 && (
        <section className="bx-card">
          <h2>Import recenti</h2>
          <div className="biz-table-wrap">
            <table className="biz-table">
              <thead><tr><th>File</th><th>Del</th><th>Stato</th><th>Prodotti</th><th /></tr></thead>
              <tbody>
                {recent.map((r) => (
                  <tr key={r.id}>
                    <th>{r.file_name}<span className="muted small"> {r.format}</span></th>
                    <td>{day(r.applied_at ?? r.created_at)}</td>
                    <td>{{ anteprima: 'Anteprima', in_corso: 'Interrotto a metà', importato: 'Importato', annullato: 'Annullato' }[r.status]}</td>
                    <td>{r.summary?.products ?? '–'}</td>
                    <td className="imp-actions">
                      {(r.status === 'anteprima' || r.status === 'in_corso') && <button type="button" className="button small" onClick={() => onOpen(r.id)}>{r.status === 'in_corso' ? 'Continua' : 'Riprendi'}</button>}
                      {(r.status === 'importato' || r.status === 'in_corso') && <button type="button" className="button small secondary" onClick={() => onUndo(r.id)}>Annulla</button>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </>
  )
}

function Preview({ p, busy, filter, onFilter, onChange, onConfirm, onCancel }: {
  p: ImportPreview
  busy: string | null
  filter: Filter
  onFilter: (f: Filter) => void
  onChange: (body: Parameters<typeof ops.importUpdate>[1]) => void
  onConfirm: () => void
  onCancel: () => void
}) {
  const s = p.summary
  const o = p.options
  const blocked = s.problems.some((x) => x.code === 'colonne' || x.code === 'doppio') || s.products === 0
  const setOption = (patch: Partial<ImportOptions>) => onChange({ options: patch })
  const mapping = Object.fromEntries(p.columns.filter((c) => c.field).map((c) => [c.field, c.index])) as Partial<Record<ImportField, number>>
  const setColumn = (index: number, field: ImportField | '') => {
    const next: Partial<Record<ImportField, number>> = {}
    for (const [f, i] of Object.entries(mapping) as [ImportField, number][]) {
      if (i !== index && f !== field) next[f] = i
    }
    if (field) next[field] = index
    onChange({ mapping: next })
  }
  const [cost, setCost] = useState(o.cost_pct === null ? '' : String(o.cost_pct))

  return (
    <>
      <section className="bx-card">
        <div className="bx-row spread">
          <div>
            <h2 className="imp-file">{p.file_name}</h2>
            <p className="muted small">{p.format.label} · titoli alla riga {p.header_row}</p>
          </div>
          <button type="button" className="button secondary small" onClick={onCancel}>Carica un altro file</button>
        </div>
        <div className="bx-kpis imp-kpis">
          <Kpi label="Carte riconosciute" value={String(s.cards)} tone="good" />
          <Kpi label="Da controllare" value={String(s.doubtful)} tone={s.doubtful ? 'gold' : undefined} />
          <Kpi label="Prodotti generici" value={String(s.generic)} />
          <Kpi label="Righe escluse" value={String(s.skipped)} tone={s.skipped ? 'bad' : undefined} />
        </div>
        <div className="bx-kpis small">
          <Kpi label="prodotti" value={String(s.products)} />
          <Kpi label="copie" value={String(s.copies)} />
          <Kpi label="valore a costo" value={eur(s.value_cost)} />
          <Kpi label="valore ai prezzi di vendita" value={eur(s.value_price)} tone="gold" />
        </div>
        {busy && <p className="imp-busy" role="status">{busy}</p>}
      </section>

      {s.problems.length > 0 && (
        <section className="bx-card">
          <h2>Da guardare prima di importare</h2>
          <ul className="imp-problems">
            {s.problems.map((x, i) => (
              <li key={i} className={`imp-${x.tone}`}>
                <span>{x.text}</span>
                {x.count > 0 && <span className="muted small"> {x.count === 1 ? 'Riga' : `${x.count} righe`}: {x.rows.slice(0, 12).join(', ')}{x.count > 12 ? '…' : ''}</span>}
              </li>
            ))}
          </ul>
        </section>
      )}

      <section className="bx-card">
        <h2>Come importare</h2>
        <fieldset className="imp-mode">
          <legend className="sr-only">Quantità</legend>
          <label><input type="radio" name="mode" checked={o.mode === 'aggiungi'} onChange={() => setOption({ mode: 'aggiungi' })} /> <strong>Aggiungi le copie del file</strong> a quelle già in magazzino</label>
          <label><input type="radio" name="mode" checked={o.mode === 'allinea'} onChange={() => setOption({ mode: 'allinea' })} /> <strong>Porta le quantità a quelle del file</strong>: il file è il mio inventario completo</label>
        </fieldset>
        <div className="imp-options">
          <label className="biz-field"><span>Lingua se il file non la dice</span>
            <select value={o.lang} onChange={(e) => setOption({ lang: e.target.value })}>{LANGS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
          </label>
          <label className="biz-field"><span>Condizione se il file non la dice</span>
            <select value={o.condition} onChange={(e) => setOption({ condition: e.target.value })}>{CONDITIONS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
          </label>
          <label className="biz-field"><span>Carte senza prezzo di vendita</span>
            <select value={o.price_missing} onChange={(e) => setOption({ price_missing: e.target.value as ImportOptions['price_missing'] })}>
              <option value="vuoto">Lasciale senza prezzo</option>
              <option value="trend">Prezzo di tendenza Cardmarket</option>
              <option value="low">Prezzo minimo Cardmarket</option>
            </select>
          </label>
          <label className="biz-field"><span>Costo se non è scritto (% del prezzo)</span>
            <input inputMode="numeric" value={cost} placeholder="es. 60" onChange={(e) => setCost(e.target.value.replace(/\D/g, '').slice(0, 3))}
              onBlur={() => setOption({ cost_pct: cost === '' ? null : Number(cost) })} />
          </label>
        </div>
        <label className="team-check"><input type="checkbox" checked={o.from_gestionale} onChange={(e) => setOption({ from_gestionale: e.target.checked })} /> Il file viene dal mio gestionale: non riscrivergli queste quantità</label>
      </section>

      <section className="bx-card">
        <h2>Colonne del file</h2>
        <p className="muted small">Ho dato un significato alle colonne leggendo i titoli. Se una è sbagliata, cambiala: l’anteprima si aggiorna.</p>
        <div className="imp-sheet">
          {p.sheets.length > 1 && (
            <label className="biz-field"><span>Foglio</span>
              <select value={p.sheet} onChange={(e) => onChange({ sheet: e.target.value })}>
                {p.sheets.map((sh) => <option key={sh.name} value={sh.name}>{sh.name} ({sh.rows} righe)</option>)}
              </select>
            </label>
          )}
          <label className="biz-field"><span>Riga dei titoli</span>
            <input type="number" min={1} max={30} value={p.header_row} onChange={(e) => onChange({ header_row: Number(e.target.value) })} />
          </label>
        </div>
        <div className="biz-table-wrap">
          <table className="biz-table imp-columns">
            <thead><tr><th>Colonna nel file</th><th>Esempi</th><th>Che cosa contiene</th></tr></thead>
            <tbody>
              {p.columns.map((c) => (
                <tr key={c.index}>
                  <th>{c.title || <span className="muted">(senza titolo)</span>}</th>
                  <td className="muted small">{c.samples.join(' · ') || '–'}</td>
                  <td>
                    <select aria-label={`Contenuto di ${c.title || 'colonna ' + (c.index + 1)}`} value={c.field ?? ''} onChange={(e) => setColumn(c.index, e.target.value as ImportField | '')}>
                      <option value="">Non usare</option>
                      {(Object.entries(p.fields) as [ImportField, string][]).map(([f, label]) => <option key={f} value={f}>{label}</option>)}
                    </select>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <Rows p={p} filter={filter} onFilter={onFilter} onChange={onChange} />

      <section className="bx-card imp-confirm">
        <p>
          Entrano in magazzino <strong>{s.products} prodotti</strong> ({s.copies} copie)
          {s.merged_rows > 0 ? `; ${s.merged_rows} righe ripetute sono state unite` : ''}.
          {s.skipped > 0 ? ` ${s.skipped} righe restano fuori.` : ''}
        </p>
        <div className="bx-row">
          <button type="button" className="button primary" disabled={blocked || !!busy} onClick={onConfirm}>
            {p.status === 'in_corso' ? 'Continua l’import' : `Importa ${s.products} prodotti`}
          </button>
          <button type="button" className="button secondary" onClick={onCancel}>Annulla</button>
        </div>
        {blocked && <p className="muted small">Prima sistema i punti segnati in rosso qui sopra.</p>}
      </section>
    </>
  )
}

function Progress({ done, total }: { done: number; total: number }) {
  const pct = total ? Math.round((done / total) * 100) : 0
  return (
    <section className="bx-card" aria-live="polite">
      <h2>Carico il magazzino…</h2>
      <div className="imp-progress" role="progressbar" aria-valuemin={0} aria-valuemax={total} aria-valuenow={done}><span style={{ width: `${pct}%` }} /></div>
      <p>{done} di {total} prodotti. Puoi lasciare aperta la pagina: se si interrompe, riprende da dove si è fermato.</p>
    </section>
  )
}

function Done({ preview, tally, onUndo, onAnother }: { preview: ImportPreview; tally: ImportTally | null; onUndo: () => void; onAnother: () => void }) {
  return (
    <section className="bx-card">
      <h2>Inventario importato</h2>
      <p>{preview.file_name} · {day(preview.applied_at ?? Date.now() / 1000)}</p>
      {tally && (
        <div className="bx-kpis">
          <Kpi label="Prodotti nuovi" value={String(tally.created)} tone="good" />
          <Kpi label="Copie caricate" value={String(tally.loaded_copies)} />
          {tally.removed_copies > 0 && <Kpi label="Copie tolte (allineamento)" value={String(tally.removed_copies)} />}
          <Kpi label="Prezzi impostati" value={String(tally.prices_set)} />
        </div>
      )}
      {tally && tally.not_lowered.length > 0 && (
        <p className="muted small">{tally.not_lowered.length} prodotti non sono scesi sotto le copie già impegnate in ordini aperti.</p>
      )}
      <div className="bx-row">
        <a className="button primary" href={paths.bizInventory}>Apri l’inventario</a>
        <button type="button" className="button secondary" onClick={onAnother}>Importa un altro file</button>
        <button type="button" className="button secondary" onClick={onUndo}>Annulla questo import</button>
      </div>
    </section>
  )
}

/** The rows of the file, with what each becomes; rows can be corrected one by one or together. */
function Rows({ p, filter, onFilter, onChange }: {
  p: ImportPreview
  filter: Filter
  onFilter: (f: Filter) => void
  onChange: (body: Parameters<typeof ops.importUpdate>[1]) => void
}) {
  const [selected, setSelected] = useState<number[]>([])
  const [editing, setEditing] = useState<number | null>(null)
  const [sets, setSets] = useState<ImportSet[] | null>(null)
  const [bulkSet, setBulkSet] = useState('')
  const [bulkCategory, setBulkCategory] = useState<Category>('sigillato')
  const needSets = () => { if (!sets) ops.importSets().then((r) => setSets(r.sets)).catch(() => setSets([])) }
  const fix = (rows: number[], o: ImportOverride | null) => {
    onChange({ overrides: Object.fromEntries(rows.map((r) => [String(r), o])) })
    setEditing(null)
    setSelected([])
  }
  const all = p.rows.map((r) => r.row)
  const toggle = (row: number) => setSelected(selected.includes(row) ? selected.filter((x) => x !== row) : [...selected, row])

  return (
    <section className="bx-card">
      <div className="bx-row spread">
        <h2>Righe del file</h2>
        <div className="bx-tabs" role="tablist" aria-label="Quali righe">
          {FILTERS.map((f) => (
            <button key={f.key} type="button" role="tab" aria-selected={filter === f.key} onClick={() => { setSelected([]); onFilter(f.key) }}>{f.label}</button>
          ))}
        </div>
      </div>
      <p className="muted small">Le righe che non riconosco puoi sistemarle a mano: scegli la carta giusta, indica il set, o dì che è un prodotto. Selezionane più di una per farlo in blocco.</p>
      {selected.length > 0 && (
        <div className="imp-bulk" role="region" aria-label="Correggi le righe selezionate">
          <strong>{selected.length === 1 ? '1 riga selezionata' : `${selected.length} righe selezionate`}</strong>
          <span className="imp-bulk-group">
            <select aria-label="Set" value={bulkSet} onFocus={needSets} onChange={(e) => setBulkSet(e.target.value)}>
              <option value="">Scegli il set…</option>
              {(sets ?? []).map((st) => <option key={st.set_id} value={st.set_id}>{st.name}{st.code ? ` · ${st.code}` : ''}{st.count ? ` · /${st.count}` : ''}</option>)}
            </select>
            <button type="button" className="button small" disabled={!bulkSet} onClick={() => fix(selected, { set_id: bulkSet })}>Assegna il set</button>
          </span>
          <span className="imp-bulk-group">
            <select aria-label="Categoria" value={bulkCategory} onChange={(e) => setBulkCategory(e.target.value as Category)}>
              {PRODUCT_CATEGORIES.map((c) => <option key={c} value={c}>{p.categories[c]}</option>)}
            </select>
            <button type="button" className="button small" onClick={() => fix(selected, { category: bulkCategory })}>Metti in categoria</button>
          </span>
          <button type="button" className="button small secondary" onClick={() => fix(selected, { skip: true })}>Escludi</button>
          <button type="button" className="button small secondary" onClick={() => fix(selected, null)}>Come nel file</button>
          <button type="button" className="text-button" onClick={() => setSelected([])}>Deseleziona</button>
        </div>
      )}
      <div className="biz-table-wrap imp-rows">
        <table className="biz-table">
          <thead>
            <tr>
              <th><input type="checkbox" aria-label="Seleziona tutte le righe mostrate" checked={selected.length > 0 && selected.length === all.length}
                onChange={(e) => setSelected(e.target.checked ? all : [])} /></th>
              <th>Riga</th><th>Nel file</th><th>Diventa</th><th>Q.tà</th><th>Cond.</th><th>Prezzo · costo</th>
            </tr>
          </thead>
          <tbody>
            {p.rows.map((r) => (
              <RowLine key={r.row} r={r} checked={selected.includes(r.row)} onCheck={() => toggle(r.row)} editing={editing === r.row}
                onEdit={() => { needSets(); setEditing(editing === r.row ? null : r.row) }}
                fix={(o) => fix([r.row], o)} sets={sets} p={p} />
            ))}
          </tbody>
        </table>
      </div>
      {p.rows_total > p.rows.length && <p className="muted small">Mostrate {p.rows.length} righe su {p.rows_total}: prima quelle da guardare.</p>}
    </section>
  )
}

function RowLine({ r, checked, onCheck, editing, onEdit, fix, sets, p }: {
  r: ImportPreview['rows'][number]
  checked: boolean
  onCheck: () => void
  editing: boolean
  onEdit: () => void
  fix: (o: ImportOverride | null) => void
  sets: ImportSet[] | null
  p: ImportPreview
}) {
  const [setId, setSetId] = useState('')
  const [number, setNumber] = useState('')
  const [slab, setSlab] = useState({ grader: r.grader && r.grader !== '?' ? r.grader : 'PSA', grade: r.grade ?? '' })
  const cost = r.cost === null ? '–' : r.cost_free ? 'Gratis' : eur(r.cost)
  return (
    <>
      <tr className={`imp-row-${r.status}`}>
        <td><input type="checkbox" aria-label={`Seleziona la riga ${r.row}`} checked={checked} onChange={onCheck} /></td>
        <td>{r.row}</td>
        <td>{r.name || '–'}<span className="muted small"> {r.set} {r.number}</span></td>
        <td>
          <span className={`imp-tag imp-tag-${r.status}`}>{STATUS_LABEL[r.status]}</span>{' '}
          {r.grader && <span className="inv-slab">{r.grader === '?' ? 'Gradata' : r.grader} {r.grade}</span>}{' '}
          {r.card ? <>{r.card.name} <span className="muted small">{r.card.set_code} {r.card.number}</span></> : r.category && !r.problem ? <span className="muted small">{p.categories[r.category]}</span> : null}
          {(r.problem || r.how || r.notes.length > 0) && (
            <span className="imp-why small">{[r.problem, r.card && r.how !== 'set e numero' ? r.how : null, ...r.notes].filter(Boolean).join(' · ')}</span>
          )}
          <button type="button" className="text-button small imp-fix" aria-expanded={editing} onClick={onEdit}>{editing ? 'Chiudi' : 'Correggi'}</button>
        </td>
        <td>{r.qty ?? '–'}</td>
        <td>{CONDITION_SHORT[r.condition] ?? r.condition} {r.lang.toUpperCase()}{r.variant !== 'normal' ? ` ${r.variant}` : ''}</td>
        <td>{r.price === null ? '–' : eur(r.price)}<span className="muted small"> · {cost}</span></td>
      </tr>
      {editing && (
        <tr className="imp-edit">
          <td colSpan={7}>
            {r.candidates.length > 0 && (
              <div className="imp-edit-part">
                <span className="imp-edit-title">Scegli la carta</span>
                <div className="imp-cands">
                  {r.candidates.map((c) => (
                    <button key={c.card_id} type="button" className={r.card?.card_id === c.card_id ? 'imp-cand on' : 'imp-cand'} onClick={() => fix({ card_id: c.card_id })}>
                      <strong>{c.name}</strong> <span>{c.set_name}</span> <span className="muted">{c.set_code} {c.number}</span>
                    </button>
                  ))}
                </div>
              </div>
            )}
            <div className="imp-edit-part">
              <span className="imp-edit-title">{r.candidates.length > 0 ? 'Oppure indica il set' : 'Indica il set'}</span>
              <div className="bx-row">
                <select aria-label="Set" value={setId} onChange={(e) => setSetId(e.target.value)}>
                  <option value="">{sets ? 'Scegli il set…' : 'Carico i set…'}</option>
                  {(sets ?? []).map((st) => <option key={st.set_id} value={st.set_id}>{st.name}{st.code ? ` · ${st.code}` : ''}{st.count ? ` · /${st.count}` : ''}</option>)}
                </select>
                <input aria-label="Numero della carta" className="imp-num" placeholder="Numero (se lo sai)" value={number} onChange={(e) => setNumber(e.target.value)} />
                <button type="button" className="button small" disabled={!setId} onClick={() => fix({ set_id: setId, number: number || undefined })}>Applica</button>
              </div>
            </div>
            <div className="imp-edit-part">
              <span className="imp-edit-title">Oppure è un prodotto</span>
              <div className="bx-row">
                {PRODUCT_CATEGORIES.map((c) => <button key={c} type="button" className="button small secondary" onClick={() => fix({ category: c })}>{p.categories[c]}</button>)}
              </div>
            </div>
            <div className="imp-edit-part">
              <span className="imp-edit-title">È una carta gradata</span>
              <div className="bx-row">
                <select aria-label="Casa di grading" value={slab.grader} onChange={(e) => setSlab({ ...slab, grader: e.target.value })}>
                  {p.graders.map((g) => <option key={g} value={g}>{g}</option>)}
                </select>
                <input aria-label="Voto" className="imp-num" placeholder="Voto" value={slab.grade} onChange={(e) => setSlab({ ...slab, grade: e.target.value })} />
                <button type="button" className="button small" onClick={() => fix({ grader: slab.grader, grade: slab.grade })}>Applica</button>
                {r.grader && <button type="button" className="text-button small" onClick={() => fix({ grader: '' })}>Non è gradata</button>}
              </div>
            </div>
            <div className="bx-row">
              <button type="button" className="button small secondary" onClick={() => fix({ skip: true })}>Escludi la riga</button>
              {r.override && <button type="button" className="text-button small" onClick={() => fix(null)}>Torna a come dice il file</button>}
            </div>
          </td>
        </tr>
      )}
    </>
  )
}
