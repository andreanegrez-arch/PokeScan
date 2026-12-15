// Archivio: the shop's backups and restores, and its files.
//   Backup e ripristino (owner): go back to a saved point, a snapshot, a moment
//     or undo one document, always with a preview first; restore points,
//     snapshots, backups with their plan, the ledger check, restores made.
//   Documenti: the archive with numbers, folders, versions and search; the
//     staff see the files meant for them and confirm reading them.
import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { useBusiness } from '../business'
import {
  ackFile,
  addRestorePoint,
  applyRestore,
  backupToImport,
  deleteFile,
  deleteRestorePoint,
  discardRestore,
  downloadFile,
  fileDetail,
  listFiles,
  makeBackup,
  previewRestore,
  restorePage,
  saveBackupPlan,
  takeSnapshot,
  uploadFile,
  type ArchiveFile,
  type BackupPlan,
  type FileDetail,
  type Restore,
  type RestorePage,
  type RestoreTarget,
} from '../businessArchive'
import { BizShell, Kpi, Notice, errorText } from '../components/BizShell'
import { navigate, paths, useTitle } from '../router'

type Message = { text: string; tone: 'ok' | 'error' | 'info' } | null

const when = (t: number) =>
  new Intl.DateTimeFormat('it-IT', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Rome' }).format(new Date(t * 1000))
const euro = (v: number | null) => (v == null ? '—' : new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(v))
const size = (b: number) => (b < 1024 ? `${b} B` : b < 1024 * 1024 ? `${Math.round(b / 1024)} KB` : `${(b / 1024 / 1024).toFixed(1).replace('.', ',')} MB`)
const REASON: Record<string, string> = { prima_import: 'Prima di un import', manuale: 'Fatta a mano', pianificata: 'Automatica' }
const STATUS: Record<Restore['status'], string> = { anteprima: 'Anteprima', in_corso: 'In corso', fatto: 'Fatto', scartato: 'Scartato' }

export function BizArchivePage({ tab }: { tab: string }) {
  useTitle('Archivio')
  const business = useBusiness()
  const owner = business.status === 'member' && business.shop.role === 'owner'
  const current = owner ? (tab === 'documenti' ? 'documenti' : 'backup') : 'documenti'
  return (
    <BizShell section="archivio" title="Archivio">
      {owner && (
        <div className="bx-tabs" role="tablist" aria-label="Archivio">
          <button type="button" role="tab" aria-selected={current === 'backup'} onClick={() => navigate(paths.bizArchive(), { replace: true })}>
            Backup e ripristino
          </button>
          <button type="button" role="tab" aria-selected={current === 'documenti'} onClick={() => navigate(paths.bizArchive('documenti'), { replace: true })}>
            Documenti
          </button>
        </div>
      )}
      {current === 'backup' ? <BackupTab /> : <DocumentsTab owner={owner} />}
    </BizShell>
  )
}

// ---------------------------------------------------------------- Backup e ripristino

function BackupTab() {
  const [page, setPage] = useState<RestorePage | null>(null)
  const [message, setMessage] = useState<Message>(null)
  const [restore, setRestore] = useState<Restore | null>(null)
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => restorePage().then(setPage, (e) => setMessage({ text: errorText(e), tone: 'error' })), [])
  useEffect(() => {
    void load()
  }, [load])

  const run = async (what: () => Promise<unknown>, ok?: string) => {
    setBusy(true)
    setMessage(null)
    try {
      await what()
      if (ok) setMessage({ text: ok, tone: 'ok' })
      await load()
    } catch (e) {
      setMessage({ text: errorText(e), tone: 'error' })
    } finally {
      setBusy(false)
    }
  }
  const preview = (target: RestoreTarget) =>
    run(async () => {
      setRestore(await previewRestore(target))
      window.scrollTo({ top: 0, behavior: 'smooth' })
    })

  if (!page) return message ? <Notice {...message} /> : <p className="muted">Carico…</p>
  return (
    <div className="arc-stack">
      {message && <Notice {...message} onClose={() => setMessage(null)} />}
      {restore ? (
        <RestoreCard
          restore={restore}
          onChange={async (r) => {
            setRestore(r)
            await load()
          }}
          onClose={() => setRestore(null)}
          onUndo={(n) => preview({ doc: `ripristino:${n}` })}
        />
      ) : (
        <GoBack page={page} busy={busy} onPreview={preview} />
      )}

      <section className="bx-card">
        <h2>Punti di ripristino</h2>
        <p className="muted small">Un segnalibro con un nome, prima di un lavoro grosso (un inventario, un riordino). Non occupa spazio: il magazzino di quel momento si ricalcola dal registro.</p>
        <PointForm busy={busy} onAdd={(label) => run(() => addRestorePoint(label), `Punto “${label}” salvato.`)} />
        {page.points.length === 0 ? (
          <p className="bx-empty">Nessun punto salvato.</p>
        ) : (
          <ul className="bx-list">
            {page.points.map((p) => (
              <li key={p.id}>
                <span>
                  <strong>{p.label}</strong> <span className="muted small">{when(p.at)}</span>
                </span>
                <span className="bx-row">
                  <button type="button" className="button secondary small" disabled={busy} onClick={() => preview({ point: p.id })}>
                    Torna qui
                  </button>
                  <button type="button" className="text-button" disabled={busy} onClick={() => run(() => deleteRestorePoint(p.id))}>
                    Togli
                  </button>
                </span>
              </li>
            ))}
          </ul>
        )}
      </section>

      <section className="bx-card">
        <div className="bx-row spread">
          <h2>Fotografie del magazzino</h2>
          <button type="button" className="button secondary small" disabled={busy} onClick={() => run(takeSnapshot, 'Fotografia fatta.')}>
            Fai una fotografia adesso
          </button>
        </div>
        <p className="muted small">Il magazzino com’era, prodotto per prodotto con prezzi e lotti. Se ne fa una da sola prima di ogni import; restano le ultime 10.</p>
        {page.snapshots.length === 0 ? (
          <p className="bx-empty">Nessuna fotografia ancora.</p>
        ) : (
          <div className="biz-table-wrap">
            <table className="bx-table">
              <thead>
                <tr>
                  <th>N.</th>
                  <th>Quando</th>
                  <th>Perché</th>
                  <th className="num">Prodotti</th>
                  <th className="num">Copie</th>
                  <th className="num">Valore a costo</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {page.snapshots.map((s) => (
                  <tr key={s.number}>
                    <td>{s.number}</td>
                    <td>{when(s.at)}</td>
                    <td>{REASON[s.reason] ?? s.reason}</td>
                    <td className="num">{s.products}</td>
                    <td className="num">{s.copies}</td>
                    <td className="num">{euro(s.value_cost)}</td>
                    <td>
                      <button type="button" className="button secondary small" disabled={busy} onClick={() => preview({ snapshot: s.number })}>
                        Torna qui
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <Backups page={page} busy={busy} run={run} />

      <section className="bx-card">
        <h2>Controllo del registro</h2>
        {page.check.ok ? (
          <p className="arc-check ok">Il registro torna: ogni giacenza è la somma dei suoi movimenti, quindi i ripristini sono esatti.</p>
        ) : (
          <>
            <p className="arc-check bad">
              {page.check.differences.length === 1 ? '1 prodotto ha' : `${page.check.differences.length} prodotti hanno`} una giacenza diversa dalla somma dei movimenti.
              Per questi il ripristino a un momento può sbagliare: usa una fotografia o un backup, e scrivici dall’Help.
            </p>
            <ul className="bx-list">
              {page.check.differences.slice(0, 10).map((d) => (
                <li key={d.sku}>
                  <span>
                    {d.name} <span className="muted small">{d.sku}</span>
                  </span>
                  <span className="muted small">
                    giacenza {d.stock}, movimenti {d.moves}
                  </span>
                </li>
              ))}
            </ul>
          </>
        )}
      </section>

      {page.restores.length > 0 && (
        <section className="bx-card">
          <h2>Ripristini</h2>
          <ul className="bx-list">
            {page.restores.map((r) => (
              <li key={r.number}>
                <span>
                  <strong>N. {r.number}</strong> {r.label}{' '}
                  <span className="muted small">
                    {STATUS[r.status]} · {when(r.done_at ?? r.created_at)}
                    {r.status === 'fatto' && ` · ${r.result.copies_out} copie tolte, ${r.result.copies_in} rimesse`}
                  </span>
                </span>
                {r.status === 'fatto' && (
                  <button type="button" className="text-button" disabled={busy} onClick={() => preview({ doc: `ripristino:${r.number}` })}>
                    Annulla questo ripristino
                  </button>
                )}
                {r.status !== 'fatto' && (
                  <button type="button" className="text-button" disabled={busy} onClick={() => setRestore(r)}>
                    Apri
                  </button>
                )}
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  )
}

/** Choose what to go back to: a saved point or snapshot, a day and time, or one document. */
function GoBack({ page, busy, onPreview }: { page: RestorePage; busy: boolean; onPreview: (t: RestoreTarget) => void }) {
  const [mode, setMode] = useState<'momento' | 'documento'>('momento')
  const [at, setAt] = useState('')
  const [doc, setDoc] = useState(page.documents[0]?.doc ?? '')
  const submit = (e: FormEvent) => {
    e.preventDefault()
    if (mode === 'momento') {
      const t = Math.floor(new Date(at).getTime() / 1000)
      if (Number.isFinite(t) && t > 0) onPreview({ at: t })
    } else if (doc) {
      onPreview({ doc })
    }
  }
  return (
    <section className="bx-card arc-goback">
      <h2>Torna indietro</h2>
      <p className="muted small">
        Prima vedi cosa cambierebbe, poi decidi. Le vendite non si annullano mai: le copie vendute nel frattempo restano vendute e te le elenco. Un ripristino si può
        annullare a sua volta.
      </p>
      <form className="bx-form-grid" onSubmit={submit}>
        <fieldset className="arc-choice">
          <legend className="sr-only">Che cosa</legend>
          <label>
            <input type="radio" name="mode" checked={mode === 'momento'} onChange={() => setMode('momento')} /> A un giorno e un’ora
          </label>
          <label>
            <input type="radio" name="mode" checked={mode === 'documento'} onChange={() => setMode('documento')} disabled={page.documents.length === 0} /> Annulla un
            documento
          </label>
        </fieldset>
        {mode === 'momento' ? (
          <label className="biz-field">
            <span>Il magazzino com’era il</span>
            <input type="datetime-local" required value={at} max={new Date().toISOString().slice(0, 16)} onChange={(e) => setAt(e.target.value)} />
          </label>
        ) : (
          <label className="biz-field">
            <span>Il documento</span>
            <select value={doc} onChange={(e) => setDoc(e.target.value)}>
              {page.documents.map((d) => (
                <option key={d.doc} value={d.doc}>
                  {d.label} · {when(d.at)}
                </option>
              ))}
            </select>
          </label>
        )}
        <button type="submit" className="button" disabled={busy}>
          Vedi cosa cambierebbe
        </button>
      </form>
      <p className="muted small">Per tornare a un punto salvato o a una fotografia usa “Torna qui” nelle liste qui sotto.</p>
    </section>
  )
}

/** A restore: its preview, then applied in blocks with progress, then the result. */
function RestoreCard({ restore, onChange, onClose, onUndo }: { restore: Restore; onChange: (r: Restore) => void; onClose: () => void; onUndo: (n: number) => void }) {
  const [working, setWorking] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const apply = async () => {
    setWorking(true)
    setError(null)
    try {
      for (;;) {
        const step = await applyRestore(restore.number)
        onChange(step)
        if (step.finished || step.status === 'fatto') break
      }
    } catch (e) {
      setError(`${errorText(e)} Quello che è già stato applicato resta: premi di nuovo “Applica” per continuare.`)
    } finally {
      setWorking(false)
    }
  }
  const discard = async () => {
    setWorking(true)
    try {
      await discardRestore(restore.number)
      onClose()
    } catch (e) {
      setError(errorText(e))
    } finally {
      setWorking(false)
    }
  }
  const nothing = restore.steps === 0
  const done = restore.status === 'fatto'
  return (
    <section className={`bx-card arc-restore ${done ? 'done' : ''}`} aria-live="polite">
      <div className="bx-row spread">
        <h2>
          Ripristino n. {restore.number}: {restore.label}
        </h2>
        <button type="button" className="text-button" onClick={onClose}>
          Chiudi
        </button>
      </div>
      {error && <Notice text={error} tone="error" />}
      {nothing && !done ? (
        <p>Non c’è niente da cambiare: il magazzino è già com’era.</p>
      ) : (
        <div className="bx-kpis">
          <Kpi label="Prodotti toccati" value={String(restore.products)} />
          <Kpi label={done ? 'Copie tolte' : 'Copie da togliere'} value={String(done ? restore.result.copies_out : restore.copies_out)} />
          <Kpi label={done ? 'Copie rimesse' : 'Copie da rimettere'} value={String(done ? restore.result.copies_in : restore.copies_in)} />
          <Kpi label={done ? 'Prezzi rimessi' : 'Prezzi da rimettere'} value={String(restore.prices)} />
          {restore.fields > 0 && <Kpi label="Schede (categoria, grading, posto)" value={String(restore.fields)} />}
        </div>
      )}
      {!done && restore.short_copies > 0 && (
        <div className="arc-short">
          <strong>
            {restore.short_copies === 1 ? '1 copia non si può togliere' : `${restore.short_copies} copie non si possono togliere`}: sono state vendute (o sono
            impegnate in un ordine) dopo quel momento, e restano vendute.
          </strong>
          <ul>
            {restore.short.slice(0, 8).map((s) => (
              <li key={s.sku}>
                {s.name} <span className="muted small">{s.sku}</span> · {s.copies}
              </li>
            ))}
          </ul>
        </div>
      )}
      {done && restore.result.already_gone.length > 0 && (
        <p className="muted small">
          Restano vendute: {restore.result.already_gone.map((g) => `${g.name} (${g.copies})`).join(', ')}.
        </p>
      )}
      {!done && restore.sample && restore.sample.length > 0 && (
        <details>
          <summary>Le prime righe</summary>
          <div className="biz-table-wrap">
            <table className="bx-table">
              <thead>
                <tr>
                  <th>Prodotto</th>
                  <th>Annulla</th>
                  <th className="num">Copie</th>
                </tr>
              </thead>
              <tbody>
                {restore.sample.map((l, i) => (
                  <tr key={i}>
                    <td>
                      {l.name} <span className="muted small">{l.sku}</span>
                    </td>
                    <td>
                      {l.what}
                      {l.when ? ` del ${when(l.when)}` : ''}
                    </td>
                    <td className="num">{l.qty > 0 ? `+${l.qty}` : l.qty}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </details>
      )}
      {restore.status === 'in_corso' && (
        <progress max={restore.steps} value={restore.applied} aria-label="Avanzamento del ripristino">
          {restore.applied} di {restore.steps}
        </progress>
      )}
      <div className="bx-row">
        {!done && !nothing && (
          <button type="button" className="button" disabled={working} onClick={apply}>
            {working ? 'Applico…' : restore.status === 'in_corso' ? 'Continua' : 'Applica il ripristino'}
          </button>
        )}
        {restore.status === 'anteprima' && (
          <button type="button" className="button secondary" disabled={working} onClick={discard}>
            Scarta
          </button>
        )}
        {done && (
          <>
            <span className="arc-done">Fatto: registrato come “Ripristino n. {restore.number}”.</span>
            <button type="button" className="button secondary" onClick={() => onUndo(restore.number)}>
              Annulla questo ripristino
            </button>
          </>
        )}
      </div>
    </section>
  )
}

function PointForm({ busy, onAdd }: { busy: boolean; onAdd: (label: string) => void }) {
  const [label, setLabel] = useState('')
  return (
    <form
      className="bx-row"
      onSubmit={(e) => {
        e.preventDefault()
        if (label.trim()) {
          onAdd(label.trim())
          setLabel('')
        }
      }}
    >
      <label className="biz-field grow">
        <span>Nome</span>
        <input value={label} maxLength={80} placeholder="Prima dell’inventario di gennaio" onChange={(e) => setLabel(e.target.value)} />
      </label>
      <button type="submit" className="button secondary" disabled={busy || !label.trim()}>
        Salva un punto adesso
      </button>
    </form>
  )
}

function Backups({ page, busy, run }: { page: RestorePage; busy: boolean; run: (what: () => Promise<unknown>, ok?: string) => Promise<void> }) {
  const [every, setEvery] = useState<BackupPlan['every']>(page.plan.every)
  const [keep, setKeep] = useState(page.plan.keep_last)
  return (
    <section className="bx-card">
      <div className="bx-row spread">
        <h2>Backup</h2>
        <button type="button" className="button secondary small" disabled={busy} onClick={() => run(makeBackup, 'Backup fatto: è qui sotto e nell’archivio, cartella Backup.')}>
          Fai un backup adesso
        </button>
      </div>
      <p className="muted small">
        Un file .zip con prodotti, lotti con i costi, movimenti e prezzi, in CSV che si aprono con Excel. Scaricalo e tienilo dove vuoi: è la copia del negozio fuori
        da Cardoscope.
      </p>
      <form
        className="bx-row"
        onSubmit={(e) => {
          e.preventDefault()
          void run(() => saveBackupPlan({ every, keep_last: keep }), 'Impostazioni dei backup salvate.')
        }}
      >
        <label className="biz-field">
          <span>Backup automatico</span>
          <select value={every} onChange={(e) => setEvery(e.target.value as BackupPlan['every'])} disabled={!page.plan.automatic}>
            <option value="mai">Mai</option>
            <option value="settimana">Ogni settimana</option>
            <option value="mese">Ogni mese</option>
          </select>
        </label>
        <label className="biz-field">
          <span>Tieni gli ultimi</span>
          <input type="number" min={1} max={60} value={keep} onChange={(e) => setKeep(Number(e.target.value))} />
        </label>
        <button type="submit" className="button secondary" disabled={busy}>
          Salva
        </button>
      </form>
      {!page.plan.automatic && <p className="muted small">Il backup automatico è incluso in Business Pro; a mano lo fai quando vuoi.</p>}
      {page.plan.last_error && <Notice text={`L’ultimo backup automatico non è riuscito: ${page.plan.last_error}`} tone="error" />}
      {page.backups.length === 0 ? (
        <p className="bx-empty">Nessun backup ancora.</p>
      ) : (
        <ul className="bx-list">
          {page.backups.map((b) => (
            <li key={b.number}>
              <span>
                <strong>N. {b.number}</strong> {b.title} <span className="muted small">{size(b.size)}</span>
              </span>
              <span className="bx-row">
                <button type="button" className="button secondary small" onClick={() => void downloadFile(b).catch(() => undefined)}>
                  Scarica
                </button>
                {page.import && (
                  <button
                    type="button"
                    className="text-button"
                    disabled={busy}
                    title="Apre l’import con questo file e “Porta le quantità a quelle del file”: prima vedi l’anteprima"
                    onClick={() =>
                      void run(async () => {
                        const imp = await backupToImport(b.number)
                        navigate(paths.bizImportOpen(imp.id))
                      })
                    }
                  >
                    Ricarica con l’import
                  </button>
                )}
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

// ---------------------------------------------------------------- Documenti

const FOLDERS: [string, string][] = [
  ['legale', 'Legale'],
  ['personale', 'Personale'],
  ['backup', 'Backup'],
  ['import', 'Import'],
  ['acquisti', 'Acquisti'],
  ['altro', 'Altro'],
]

function DocumentsTab({ owner }: { owner: boolean }) {
  const [folder, setFolder] = useState('')
  const [q, setQ] = useState('')
  const [files, setFiles] = useState<ArchiveFile[] | null>(null)
  const [message, setMessage] = useState<Message>(null)
  const [uploading, setUploading] = useState<{ replaces: ArchiveFile | null } | null>(null)
  const [detail, setDetail] = useState<FileDetail | null>(null)
  const load = useCallback(
    () => listFiles({ folder, q: q.trim() }).then((r) => setFiles(r.files), (e) => setMessage({ text: errorText(e), tone: 'error' })),
    [folder, q],
  )
  useEffect(() => {
    const t = setTimeout(() => void load(), q ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, q])

  if (!owner) {
    return (
      <div className="arc-stack">
        {message && <Notice {...message} onClose={() => setMessage(null)} />}
        <p className="muted">I documenti che il negozio ti chiede di leggere: scaricali e conferma quando li hai letti.</p>
        {files === null ? null : files.length === 0 ? (
          <p className="bx-empty">Nessun documento da leggere.</p>
        ) : (
          <ul className="bx-list">
            {files.map((f) => (
              <li key={f.number}>
                <span>
                  <strong>{f.title}</strong> <span className="muted small">n. {f.number} · versione {f.version} · {when(f.created_at)}</span>
                </span>
                <span className="bx-row">
                  <button type="button" className="button secondary small" onClick={() => void downloadFile(f).catch(() => undefined)}>
                    Scarica
                  </button>
                  {f.acked ? (
                    <span className="arc-acked">Letto</span>
                  ) : (
                    <button
                      type="button"
                      className="button small"
                      onClick={() =>
                        void ackFile(f.number).then(
                          () => load(),
                          (e) => setMessage({ text: errorText(e), tone: 'error' }),
                        )
                      }
                    >
                      Ho letto e capito
                    </button>
                  )}
                </span>
              </li>
            ))}
          </ul>
        )}
      </div>
    )
  }

  return (
    <div className="arc-stack">
      {message && <Notice {...message} onClose={() => setMessage(null)} />}
      <div className="bx-row spread">
        <div className="arc-folders" role="group" aria-label="Cartelle">
          <button type="button" aria-pressed={folder === ''} onClick={() => setFolder('')}>
            Tutte
          </button>
          {FOLDERS.map(([id, label]) => (
            <button key={id} type="button" aria-pressed={folder === id} onClick={() => setFolder(id)}>
              {label}
            </button>
          ))}
        </div>
        <button type="button" className="button small" onClick={() => setUploading({ replaces: null })}>
          Carica un file
        </button>
      </div>
      <label className="biz-field grow">
        <span>Cerca</span>
        <input type="search" value={q} placeholder="Numero, titolo o parole dentro il file" onChange={(e) => setQ(e.target.value)} />
      </label>
      {uploading && (
        <UploadForm
          replaces={uploading.replaces}
          folder={folder}
          onDone={(f) => {
            setUploading(null)
            setMessage({ text: `Archiviato come n. ${f.number}${f.version > 1 ? ` (versione ${f.version})` : ''}.`, tone: 'ok' })
            void load()
          }}
          onCancel={() => setUploading(null)}
        />
      )}
      {detail && <FileDetailCard file={detail} onClose={() => setDetail(null)} />}
      {files === null ? null : files.length === 0 ? (
        <p className="bx-empty">{q || folder ? 'Nessun file trovato.' : 'L’archivio è vuoto: carica il primo file, o fai un backup.'}</p>
      ) : (
        <div className="biz-table-wrap">
          <table className="bx-table arc-files">
            <thead>
              <tr>
                <th>N.</th>
                <th>Titolo</th>
                <th>Cartella</th>
                <th>Data</th>
                <th className="num">Dimensione</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {files.map((f) => (
                <tr key={f.number}>
                  <td>{f.number}</td>
                  <td>
                    <button type="button" className="arc-title" onClick={() => void fileDetail(f.number).then(setDetail)}>
                      {f.title}
                    </button>
                    <span className="arc-tags">
                      {f.version > 1 && <span className="badge">v{f.version}</span>}
                      {f.for_staff && (
                        <span className={`badge ${f.staff && f.acks >= f.staff ? 'ok' : ''}`}>
                          letto da {f.acks} su {f.staff ?? 0}
                        </span>
                      )}
                      {f.retain_until && <span className="badge">da tenere fino al {new Date(f.retain_until).toLocaleDateString('it-IT')}</span>}
                    </span>
                  </td>
                  <td>{f.folder_label}</td>
                  <td>{when(f.created_at)}</td>
                  <td className="num">{size(f.size)}</td>
                  <td className="arc-actions">
                    <button type="button" className="text-button" onClick={() => void downloadFile(f).catch(() => undefined)}>
                      Scarica
                    </button>
                    {f.folder !== 'backup' && (
                      <button type="button" className="text-button" onClick={() => setUploading({ replaces: f })}>
                        Nuova versione
                      </button>
                    )}
                    <button
                      type="button"
                      className="text-button"
                      onClick={() =>
                        confirm(`Togliere dall’archivio “${f.title}” (n. ${f.number})?`) &&
                        void deleteFile(f.number).then(
                          () => load(),
                          (e) => setMessage({ text: errorText(e), tone: 'error' }),
                        )
                      }
                    >
                      Togli
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}

function UploadForm({ replaces, folder, onDone, onCancel }: { replaces: ArchiveFile | null; folder: string; onDone: (f: ArchiveFile) => void; onCancel: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [title, setTitle] = useState(replaces?.title ?? '')
  const [where, setWhere] = useState(replaces?.folder ?? (folder || 'legale'))
  const [forStaff, setForStaff] = useState(replaces?.for_staff ?? false)
  const [keep, setKeep] = useState(replaces?.retain_until ?? '')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const submit = (e: FormEvent) => {
    e.preventDefault()
    if (!file) return
    if (file.size > 8 * 1024 * 1024) {
      setError('Il file supera 8 MB.')
      return
    }
    setBusy(true)
    setError(null)
    const reader = new FileReader()
    reader.onload = async () => {
      const url = String(reader.result)
      try {
        onDone(
          await uploadFile({
            folder: where,
            title: title.trim() || file.name,
            file_name: file.name,
            content: url.slice(url.indexOf(',') + 1),
            for_staff: forStaff,
            retain_until: keep || null,
            replaces: replaces?.number ?? null,
          }),
        )
      } catch (err) {
        setError(errorText(err))
      } finally {
        setBusy(false)
      }
    }
    reader.onerror = () => {
      setError('Non riesco a leggere il file dal dispositivo: riprova.')
      setBusy(false)
    }
    reader.readAsDataURL(file)
  }
  return (
    <form className="bx-card arc-upload" onSubmit={submit}>
      <h2>{replaces ? `Nuova versione di “${replaces.title}” (n. ${replaces.number})` : 'Carica un file'}</h2>
      {error && <Notice text={error} tone="error" />}
      <div className="bx-form-grid">
        <label className="biz-field wide">
          <span>File (fino a 8 MB)</span>
          <input type="file" required onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
        </label>
        <label className="biz-field">
          <span>Titolo</span>
          <input value={title} maxLength={160} placeholder="Accordo sul trattamento dei dati" onChange={(e) => setTitle(e.target.value)} />
        </label>
        <label className="biz-field">
          <span>Cartella</span>
          <select value={where} disabled={replaces !== null} onChange={(e) => setWhere(e.target.value)}>
            {FOLDERS.filter(([id]) => id !== 'backup').map(([id, label]) => (
              <option key={id} value={id}>
                {label}
              </option>
            ))}
          </select>
        </label>
        <label className="biz-field">
          <span>Da conservare fino al</span>
          <input type="date" value={keep} onChange={(e) => setKeep(e.target.value)} />
        </label>
        <label className="arc-check-field">
          <input type="checkbox" checked={forStaff} onChange={(e) => setForStaff(e.target.checked)} /> Da far leggere ai dipendenti (lo vedono e confermano la lettura)
        </label>
      </div>
      <div className="bx-row">
        <button type="submit" className="button" disabled={busy || !file}>
          {busy ? 'Carico…' : 'Archivia'}
        </button>
        <button type="button" className="button secondary" onClick={onCancel}>
          Annulla
        </button>
      </div>
    </form>
  )
}

function FileDetailCard({ file, onClose }: { file: FileDetail; onClose: () => void }) {
  return (
    <section className="bx-card">
      <div className="bx-row spread">
        <h2>
          N. {file.number} · {file.title}
        </h2>
        <button type="button" className="text-button" onClick={onClose}>
          Chiudi
        </button>
      </div>
      <p className="muted small">
        {file.file_name} · {size(file.size)} · {file.folder_label} · caricato il {when(file.created_at)}
      </p>
      <p className="muted small arc-hash">Impronta SHA-256: {file.sha256}</p>
      {file.versions.length > 1 && (
        <>
          <h3>Versioni</h3>
          <ul className="bx-list">
            {file.versions.map((v) => (
              <li key={v.number}>
                <span>
                  Versione {v.version} · n. {v.number}
                </span>
                <span className="bx-row">
                  <span className="muted small">{when(v.created_at)}</span>
                  {v.deleted ? (
                    <span className="muted small">tolta</span>
                  ) : (
                    <button type="button" className="text-button" onClick={() => void downloadFile({ number: v.number, file_name: file.file_name }).catch(() => undefined)}>
                      Scarica
                    </button>
                  )}
                </span>
              </li>
            ))}
          </ul>
        </>
      )}
      {file.readers && (
        <>
          <h3>Chi l’ha letto</h3>
          {file.readers.length === 0 ? (
            <p className="muted small">Nessun dipendente nel negozio.</p>
          ) : (
            <ul className="bx-list">
              {file.readers.map((r) => (
                <li key={r.email}>
                  <span>{r.email}</span>
                  <span className={r.acked_at ? 'arc-acked' : 'muted small'}>{r.acked_at ? `Letto il ${when(r.acked_at)}` : 'Non ancora'}</span>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </section>
  )
}
