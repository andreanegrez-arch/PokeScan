// Help for everyone, from the app's main menu. Signed in: a report to
// Cardoscope (a shop member's report becomes a ticket of the shop, and the
// shop's disputes are one tap away). Signed out: sign in, or write by e-mail.
import { useEffect, useState, type FormEvent } from 'react'
import { AccountError, useAccount } from '../account'
import { ops } from '../businessOps'
import { AccountPanel } from '../components/AccountPanel'
import { useLang } from '../i18n'
import { paths, useTitle } from '../router'

type Kinds = Awaited<ReturnType<typeof ops.helpKinds>>

export function HelpPage() {
  const { t } = useLang()
  const h = t.help
  useTitle(h.title)
  const account = useAccount()
  const [kinds, setKinds] = useState<Kinds | null>(null)

  useEffect(() => {
    if (account.status !== 'signed-in') return
    ops.helpKinds().then(setKinds).catch(() => setKinds(null))
  }, [account.status])

  return (
    <section className="page narrow help-page">
      <h1>{h.title}</h1>
      <p className="lead">{h.intro}</p>

      {kinds?.member && (
        <section className="panel help-shop" aria-labelledby="help-shop-title">
          <h2 id="help-shop-title">{h.shopTitle}</h2>
          <p className="muted">{h.shopText}</p>
          <div className="biz-actions">
            <a className="button secondary small" href={paths.bizHelp('contestazione')}>
              {h.openDispute}
            </a>
            <a className="button secondary small" href={paths.bizHelp('lista')}>
              {h.disputes}
            </a>
          </div>
        </section>
      )}

      <section className="panel" aria-labelledby="help-report-title">
        <h2 id="help-report-title">{h.reportTitle}</h2>
        {account.status === 'checking' ? null : account.status === 'signed-in' ? (
          <ReportForm member={kinds?.member ?? false} shopCategories={kinds?.member ? kinds.tickets : null} />
        ) : (
          <>
            <p>{h.signedOut}</p>
            <p>
              <a href="mailto:info@cardoscope.app">{h.email}</a>
            </p>
            <AccountPanel />
          </>
        )}
      </section>
    </section>
  )
}

function ReportForm({ member, shopCategories }: { member: boolean; shopCategories: Record<string, string> | null }) {
  const { t } = useLang()
  const h = t.help
  // A shop member reports about the shop's tools too (server labels, in Italian like the shop pages).
  const categories = shopCategories ?? h.categories
  const [form, setForm] = useState({ category: 'scansione', subject: '', body: '' })
  const [sent, setSent] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(event: FormEvent) {
    event.preventDefault()
    setBusy(true)
    setError(null)
    setSent(null)
    try {
      const context = { screen: document.referrer ? new URL(document.referrer).pathname : 'help' }
      const answer = await ops.supportReport({ ...form, category: categories[form.category] ? form.category : 'altro', context })
      setSent(answer.number)
      setForm({ ...form, subject: '', body: '' })
    } catch (failure) {
      setError(failure instanceof AccountError && failure.status === 429 ? h.tooMany : h.error)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form className="help-form" onSubmit={submit}>
      {member && <p className="small muted">{h.shopReport}</p>}
      <fieldset className="bx-choices">
        <legend>{h.about}</legend>
        {Object.entries(categories).map(([id, label]) => (
          <label key={id} className={form.category === id ? 'bx-choice on' : 'bx-choice'}>
            <input
              type="radio"
              name="category"
              value={id}
              checked={form.category === id}
              onChange={() => setForm({ ...form, category: id })}
            />
            {label}
          </label>
        ))}
      </fieldset>
      <label className="biz-field">
        <span>{h.subject}</span>
        <input required maxLength={120} value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} />
      </label>
      <label className="biz-field">
        <span>{h.body}</span>
        <textarea
          required
          rows={5}
          maxLength={4000}
          placeholder={h.bodyPlaceholder}
          value={form.body}
          onChange={(e) => setForm({ ...form, body: e.target.value })}
        />
      </label>
      <button className="button primary" disabled={busy}>
        {h.send}
      </button>
      {sent && (
        <p className="muted" role="status">
          {h.sent(sent)}
        </p>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </form>
  )
}
