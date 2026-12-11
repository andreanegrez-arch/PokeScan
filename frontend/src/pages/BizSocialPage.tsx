// Social studio: style -> goal -> details -> drafts checked against the
// rules -> publish -> numbers. Plus the report (what worked) and the plan
// (what to post next, and why).
import { useEffect, useState } from 'react'
import { useBusiness } from '../business'
import { ops, day, eur, type PlanIdea, type Platform, type Post, type Product, type SocialOptions } from '../businessOps'
import { BizShell, Kpi, Notice, errorText } from '../components/BizShell'
import { useTitle } from '../router'

const PLATFORM_NAME: Record<string, string> = { instagram: 'Instagram', facebook: 'Facebook', discord: 'Discord', twitch: 'Twitch', youtube: 'YouTube', ebay: 'eBay (testo annuncio)' }
const LEVEL_LABEL = { block: 'Blocca', fixed: 'Corretto', warn: 'Da guardare', info: 'Da sapere' }
const METRIC_LABEL: Record<string, string> = { views: 'Visualizzazioni', reach: 'Copertura', likes: 'Mi piace', comments: 'Commenti', shares: 'Condivisioni', saves: 'Salvataggi', replies: 'Risposte', interactions: 'Interazioni', follows: 'Nuovi follower', profile_visits: 'Visite al profilo', taps: 'Tocchi' }

export function BizSocialPage() {
  useTitle('Social')
  const [tab, setTab] = useState<'studio' | 'report' | 'piano'>('studio')
  const [prefill, setPrefill] = useState<PlanIdea | null>(null)
  return (
    <BizShell section="vendite" title="Social">
      <div className="bx-tabs" role="tablist">
        {(['studio', 'report', 'piano'] as const).map((t) => (
          <button key={t} type="button" role="tab" aria-selected={tab === t} onClick={() => setTab(t)}>
            {{ studio: 'Crea un post', report: 'Risultati', piano: 'Piano suggerito' }[t]}
          </button>
        ))}
      </div>
      {tab === 'studio' && <Studio prefill={prefill} />}
      {tab === 'report' && <SocialReport />}
      {tab === 'piano' && <Plan onUse={(idea) => { setPrefill(idea); setTab('studio') }} />}
    </BizShell>
  )
}

function Studio({ prefill }: { prefill: PlanIdea | null }) {
  const [options, setOptions] = useState<SocialOptions | null>(null)
  const [style, setStyle] = useState(prefill?.style ?? 'amichevole')
  const [goal, setGoal] = useState(prefill?.goal ?? 'nuovi_arrivi')
  const [platforms, setPlatforms] = useState<Platform[]>(prefill?.platforms ?? ['instagram'])
  const [story, setStory] = useState(true)
  const [products, setProducts] = useState<Product[]>([])
  const [picked, setPicked] = useState<string[]>(prefill?.product_ids ?? [])
  const [prices, setPrices] = useState<Record<string, string>>({})
  const [event, setEvent] = useState({ title: '', date: '', time: '', place: '', fee: '' })
  const [contest, setContest] = useState({ prize: '', starts: '', ends: '', prema_ref: '', rules_url: '' })
  const [notice, setNotice] = useState('')
  const [hashtags, setHashtags] = useState('')
  const [posts, setPosts] = useState<Post[]>([])
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    ops.socialOptions().then(setOptions).catch((e) => setError(errorText(e)))
    ops.products({ stock: 1, limit: 60 }).then((r) => setProducts(r.products)).catch(() => undefined)
  }, [])
  if (!options) return error ? <Notice text={error} tone="error" /> : null
  const needs = options.goals[goal]?.needs ?? []

  const generate = async () => {
    setBusy(true)
    setError('')
    try {
      const r = await ops.createPosts({
        style, goal, platforms, product_ids: picked, hashtags: hashtags.split(/[\s,#]+/).filter(Boolean),
        new_prices: Object.fromEntries(Object.entries(prices).map(([k, v]) => [k, parseFloat(v.replace(',', '.'))])),
        event, contest, notice, kind: { instagram: story ? 'storia' : 'post' },
      })
      setPosts(r.posts)
    } catch (e) {
      setError(errorText(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      {error && <Notice text={error} tone="error" onClose={() => setError('')} />}
      <section className="bx-card">
        <h2>1. Stile di comunicazione</h2>
        <div className="bx-choices">
          {Object.entries(options.styles).map(([id, s]) => (
            <button key={id} type="button" className={style === id ? 'bx-choice on' : 'bx-choice'} aria-pressed={style === id} onClick={() => setStyle(id)}>
              <strong>{s.label}</strong>
              <span>{s.voice}</span>
            </button>
          ))}
        </div>
        <h2>2. Obiettivo del messaggio</h2>
        <div className="bx-choices">
          {Object.entries(options.goals).map(([id, g]) => (
            <button key={id} type="button" className={goal === id ? 'bx-choice on' : 'bx-choice'} aria-pressed={goal === id} onClick={() => setGoal(id)}>
              <strong>{g.label}</strong>
            </button>
          ))}
        </div>
        <h2>3. Dove e cosa</h2>
        <div className="bx-platforms">
          {Object.keys(options.formats).map((p) => {
            const mode = options.connected[p]
            const on = platforms.includes(p as Platform)
            return (
              <label key={p} className={on ? 'bx-toggle on' : 'bx-toggle'}>
                <input type="checkbox" checked={on} onChange={() => setPlatforms(on ? platforms.filter((x) => x !== p) : [...platforms, p as Platform])} />
                {PLATFORM_NAME[p]}
                <span className="muted small">{p === 'ebay' ? 'copia e incolla' : mode === 'simulazione' ? 'simulazione' : mode ? 'collegato' : 'da collegare'}</span>
              </label>
            )
          })}
        </div>
        {platforms.includes('instagram') && (
          <label className="bx-toggle">
            <input type="checkbox" checked={story} onChange={(e) => setStory(e.target.checked)} /> Su Instagram come storia (altrimenti post)
          </label>
        )}
        {needs.includes('products') && (
          <div className="bx-pick-cards">
            {products.map((p) => {
              const on = picked.includes(p.id)
              return (
                <label key={p.id} className={on ? 'bx-pick on' : 'bx-pick'}>
                  <input type="checkbox" checked={on} onChange={() => setPicked(on ? picked.filter((x) => x !== p.id) : [...picked, p.id].slice(0, 6))} />
                  <span>{p.name}<span className="muted small"> {p.set_code} {p.number} · {eur(p.price)}</span></span>
                  {on && needs.includes('new_prices') && (
                    <input className="bx-price" inputMode="decimal" placeholder="Nuovo €" aria-label={`Nuovo prezzo di ${p.name}`}
                      value={prices[p.id] ?? ''} onChange={(e) => setPrices({ ...prices, [p.id]: e.target.value })} />
                  )}
                </label>
              )
            })}
          </div>
        )}
        {needs.includes('event') && (
          <div className="bx-form-grid">
            {(['title', 'date', 'time', 'place', 'fee'] as const).map((k) => (
              <label key={k} className="biz-field"><span>{{ title: 'Titolo', date: 'Data', time: 'Ora', place: 'Luogo', fee: 'Iscrizione' }[k]}</span>
                <input value={event[k]} onChange={(e) => setEvent({ ...event, [k]: e.target.value })} /></label>
            ))}
          </div>
        )}
        {needs.includes('contest') && (
          <div className="bx-form-grid">
            <p className="bx-channel-note wide">In Italia un concorso a premi va comunicato al Ministero (Prema online) almeno 15 giorni prima, con regolamento e cauzione.</p>
            {(['prize', 'starts', 'ends', 'prema_ref', 'rules_url'] as const).map((k) => (
              <label key={k} className="biz-field"><span>{{ prize: 'Premio', starts: 'Dal', ends: 'Al', prema_ref: 'Riferimento comunicazione al Ministero', rules_url: 'Link al regolamento' }[k]}</span>
                <input value={contest[k]} onChange={(e) => setContest({ ...contest, [k]: e.target.value })} /></label>
            ))}
          </div>
        )}
        {needs.includes('notice') && (
          <label className="biz-field"><span>Avviso</span><textarea rows={3} value={notice} onChange={(e) => setNotice(e.target.value)} /></label>
        )}
        <label className="biz-field"><span>Hashtag (facoltativi)</span><input value={hashtags} placeholder="pokemontcg gallarate" onChange={(e) => setHashtags(e.target.value)} /></label>
        <button type="button" className="button primary" disabled={busy || platforms.length === 0} onClick={generate}>
          {busy ? 'Scrivo…' : options.ai ? 'Scrivi con l\'IA' : 'Prepara le bozze'}
        </button>
      </section>
      {posts.map((post) => <Draft key={post.id} post={post} onChange={(p) => setPosts(posts.map((x) => (x.id === p.id ? p : x)))} />)}
    </>
  )
}

function Draft({ post, onChange }: { post: Post; onChange: (p: Post) => void }) {
  const business = useBusiness()
  const [text, setText] = useState(post.content.text)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const run = async (fn: () => Promise<Post>) => {
    setBusy(true)
    setError('')
    try {
      onChange(await fn())
    } catch (e) {
      setError(errorText(e))
    } finally {
      setBusy(false)
    }
  }
  const published = post.status === 'pubblicato' || post.status === 'manuale'
  return (
    <article className="bx-card bx-draft">
      <header className="bx-channel-head">
        <h2>{PLATFORM_NAME[post.platform]} · {post.kind}</h2>
        <span className={published ? 'bx-badge good' : post.compliance.ok ? 'bx-badge' : 'bx-badge bad'}>
          {published ? (post.simulated ? 'Pubblicato in simulazione' : post.status === 'manuale' ? 'Da incollare' : 'Pubblicato') : post.compliance.ok ? 'Bozza pronta' : 'Bloccato'}
        </span>
      </header>
      <div className="bx-draft-body">
        {post.content.image_url && <img className={post.kind === 'storia' ? 'bx-story' : 'bx-square'} src={post.content.image_url} alt={`Anteprima: ${post.content.title}`} />}
        <div className="grow">
          <label className="biz-field">
            <span>Testo {post.source === 'ia' ? '(scritto con IA, da rileggere)' : ''}</span>
            <textarea rows={8} value={text} disabled={published} onChange={(e) => setText(e.target.value)} />
          </label>
          <ul className="bx-issues">
            {post.compliance.issues.map((i, n) => (
              <li key={n} className={i.level}>
                <strong>{LEVEL_LABEL[i.level]}</strong> {i.message} <span className="muted small">{i.law}</span>
              </li>
            ))}
          </ul>
          {error && <Notice text={error} tone="error" />}
          {!published && (
            <div className="bx-row">
              {text !== post.content.text && <button type="button" className="button" disabled={busy} onClick={() => run(() => ops.editPost(post.id, { text }))}>Ricontrolla il testo</button>}
              <button type="button" className="button primary" disabled={busy || !post.compliance.ok || text !== post.content.text} onClick={() => run(() => ops.publish(post.id))}>
                {post.platform === 'ebay' ? 'Segna come copiato' : 'Approva e pubblica'}
              </button>
            </div>
          )}
          {post.status === 'manuale' && post.platform !== 'ebay' && <p className="muted">YouTube non consente ancora la pubblicazione da altre app: copia il testo nella sezione Post di YouTube Studio.</p>}
          {post.status === 'errore' && <p className="bx-channel-error">{post.error}</p>}
          {post.status === 'pubblicato' && (
            <div>
              <div className="bx-kpis small">
                {post.metrics ? Object.entries(post.metrics).filter(([k]) => k !== '_note').map(([k, v]) => <Kpi key={k} label={METRIC_LABEL[k] ?? k} value={String(v)} />)
                  : <span className="muted">I numeri arrivano dopo la prima ora.</span>}
              </div>
              {post.simulated && <p className="muted small">Numeri della simulazione: mostrano il report, non sono previsioni.</p>}
              <button type="button" className="button" disabled={busy} onClick={() => run(async () => { await ops.refreshMetrics(); return (await ops.posts(post.batch_id)).posts.find((p) => p.id === post.id)! })}>
                Aggiorna i numeri
              </button>
            </div>
          )}
          {business.status === 'member' && business.shop.plan === 'free' && !published && !post.simulated && <p className="muted small">La pubblicazione sugli account veri è inclusa in Pro.</p>}
        </div>
      </div>
    </article>
  )
}

function SocialReport() {
  const [data, setData] = useState<Awaited<ReturnType<typeof ops.socialReport>> | null>(null)
  useEffect(() => {
    ops.socialReport(30).then(setData).catch(() => undefined)
  }, [])
  if (!data) return null
  if (data.posts.length === 0) return <p className="bx-empty">Ancora nessun post pubblicato negli ultimi 30 giorni.</p>
  return (
    <>
      <section className="bx-card">
        <h2>Per piattaforma</h2>
        <div className="bx-kpis">
          {Object.entries(data.by_platform).map(([p, s]) => (
            <Kpi key={p} label={`${PLATFORM_NAME[p]}: ${s.posts} post, copertura media`} value={s.avg_reach === null ? '–' : String(s.avg_reach)} />
          ))}
        </div>
        <h2>Quale stile funziona</h2>
        <table className="biz-table">
          <thead><tr><th>Stile</th><th>Post</th><th>Copertura media</th><th>Interazioni medie</th><th>Tasso di interazione</th></tr></thead>
          <tbody>
            {Object.entries(data.by_style).map(([s, v]) => (
              <tr key={s}><th>{s}</th><td>{v.posts}</td><td>{v.avg_reach ?? '–'}</td><td>{v.avg_interactions ?? '–'}</td><td>{v.rate === null ? '–' : `${v.rate}%`}</td></tr>
            ))}
          </tbody>
        </table>
      </section>
      <section className="bx-card">
        <h2>Post</h2>
        <table className="biz-table">
          <thead><tr><th>Post</th><th>Pubblicato</th><th>Copertura</th><th>Interazioni</th><th>Tasso</th></tr></thead>
          <tbody>
            {data.posts.map((p) => (
              <tr key={p.id}><th>{PLATFORM_NAME[p.platform]} · {p.title}</th><td>{day(p.published_at, true)}</td><td>{p.metrics?.reach ?? p.metrics?.views ?? '–'}</td><td>{p.metrics?.interactions ?? '–'}</td><td>{p.rate === null ? '–' : `${p.rate}%`}</td></tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  )
}

function Plan({ onUse }: { onUse: (idea: PlanIdea) => void }) {
  const [plan, setPlan] = useState<Awaited<ReturnType<typeof ops.plan>> | null>(null)
  const [error, setError] = useState('')
  useEffect(() => {
    ops.plan().then(setPlan).catch((e) => setError(errorText(e)))
  }, [])
  if (error) return <Notice text={error} tone="error" />
  if (!plan) return null
  return (
    <section className="bx-card">
      <h2>Prossime due settimane</h2>
      <p className="muted">Suggerimenti dai dati del negozio: arrivi, carte ferme in magazzino, risultati dei post. Scegli tu cosa pubblicare.</p>
      <ol className="bx-plan">
        {plan.plan.map((idea, i) => (
          <li key={i}>
            <div className="bx-channel-head">
              <strong>{new Date(idea.date).toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long' })}, {idea.time}</strong>
              <button type="button" className="button" onClick={() => onUse(idea)}>Prepara</button>
            </div>
            <p>{idea.goal.replace(/_/g, ' ')} · stile {idea.style} · {idea.platforms.map((p) => PLATFORM_NAME[p]).join(', ')}</p>
            <p className="muted small">{idea.reason}</p>
          </li>
        ))}
      </ol>
      <h3>Da ricordare</h3>
      <ul>{plan.reminders.map((r) => <li key={r}>{r}</li>)}</ul>
      {plan.review && <p className="bx-channel-note">{plan.review}</p>}
    </section>
  )
}
