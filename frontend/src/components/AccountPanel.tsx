import { useState, type FormEvent } from 'react'
import { AccountError, deleteAccount, requestLink, signOut, useAccount } from '../account'
import { useLang, type Strings } from '../i18n'

/** Sign in with an e-mail link to save the collection online; once in, its state. */
export function AccountPanel() {
  const account = useAccount()
  const { t } = useLang()

  if (account.status === 'checking') return null
  if (account.status === 'unavailable') {
    return <p className="muted small">{t.accountUnavailable}</p>
  }
  if (account.status === 'signed-in') {
    return <SignedIn email={account.email} sync={t.syncStates[account.sync]} error={account.sync === 'error'} />
  }
  return <SignInForm />
}

function SignInForm() {
  const { lang, t } = useLang()
  const [email, setEmail] = useState('')
  const [sentTo, setSentTo] = useState<string | null>(null)
  const [sending, setSending] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function submit(event: FormEvent) {
    event.preventDefault()
    setSending(true)
    setError(null)
    try {
      await requestLink(email.trim(), lang)
      setSentTo(email.trim())
    } catch (failure) {
      setError(loginError(t, failure))
    } finally {
      setSending(false)
    }
  }

  return (
    <section className="panel" aria-labelledby="account-title">
      <h2 id="account-title">{t.accountTitle}</h2>
      {sentTo ? (
        <>
          <p role="status">✉️ {t.linkSent(sentTo)}</p>
          <button type="button" className="text-button" onClick={() => setSentTo(null)}>
            {t.otherEmail}
          </button>
        </>
      ) : (
        <>
          <p className="muted">{t.accountPitch}</p>
          <form className="login-form" onSubmit={submit}>
            <label>
              <span className="visually-hidden">{t.email}</span>
              <input
                type="email"
                required
                autoComplete="email"
                placeholder={t.email}
                value={email}
                onChange={(event) => setEmail(event.target.value)}
              />
            </label>
            <button type="submit" className="button" disabled={sending}>
              {sending ? t.sending : t.sendLink}
            </button>
          </form>
          {error && (
            <p className="error" role="alert">
              {error}
            </p>
          )}
        </>
      )}
    </section>
  )
}

function SignedIn({ email, sync, error }: { email: string; sync: string; error: boolean }) {
  const { t } = useLang()
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState<string | null>(null)

  async function act(action: () => Promise<void>, message: string) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
    } catch {
      setFailure(message)
      setBusy(false)
    }
  }

  return (
    <section className="panel account-panel" aria-label={t.accountTitle}>
      <div className="panel-head">
        <p>
          <strong>{t.signedInAs(email)}</strong>
          <br />
          <span className={error ? 'error small' : 'muted small'}>
            {error ? '⚠️' : '☁️'} {sync}
          </span>
        </p>
        <span className="account-actions">
          <button
            type="button"
            className="button secondary small"
            disabled={busy}
            onClick={() => act(signOut, t.signOutFailed)}
          >
            {t.signOut}
          </button>
          <button
            type="button"
            className="text-button"
            disabled={busy}
            onClick={() => confirm(t.deleteConfirm) && act(deleteAccount, t.accountUnreachable)}
          >
            {t.deleteAccount}
          </button>
        </span>
      </div>
      {failure && (
        <p className="error" role="alert">
          {failure}
        </p>
      )}
    </section>
  )
}

function loginError(t: Strings, error: unknown): string {
  if (error instanceof AccountError) {
    if (error.status === 422) return t.invalidEmail
    if (error.status === 429) return t.tooManyLinks
    if (error.status === 502) return t.mailFailed
  }
  return t.accountUnreachable
}
