import { useState, type FormEvent } from 'react'
import { AccountError, deleteAccount, requestCode, signOut, useAccount, verifyCode } from '../account'
import { useLang, type Strings } from '../i18n'
import { paths } from '../router'
import { RobotCheck, useRobotCheckNeeded } from './RobotCheck'

/** Sign in with an e-mailed code to save the collection online; once in, its state. */
/** Sign-in box. title and pitch replace the default ones (about saving the collection) where the context is another, e.g. a shop's invite. */
export function AccountPanel({ title, pitch }: { title?: string; pitch?: string } = {}) {
  const account = useAccount()
  const { t } = useLang()

  if (account.status === 'checking') return null
  if (account.status === 'unavailable') {
    return <p className="muted small">{t.accountUnavailable}</p>
  }
  if (account.status === 'signed-in') {
    return <SignedIn email={account.email} sync={t.syncStates[account.sync]} error={account.sync === 'error'} />
  }
  return <SignInForm title={title} pitch={pitch} />
}

/** Two steps: the e-mail, then the 6-digit code sent to it. */
function SignInForm({ title, pitch }: { title?: string; pitch?: string }) {
  const { lang, t } = useLang()
  const [email, setEmail] = useState('')
  const [sentTo, setSentTo] = useState<string | null>(null)
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  // The "not a robot" check, when the server has it on: a new token for each code asked.
  const checkNeeded = useRobotCheckNeeded()
  const [token, setToken] = useState<string | null>(null)
  const [round, setRound] = useState(0)
  const waitingForCheck = checkNeeded === null || (checkNeeded && token === null)

  async function run(action: () => Promise<void>) {
    setBusy(true)
    setError(null)
    try {
      await action()
    } catch (failure) {
      setError(accountError(t, failure))
    } finally {
      setBusy(false)
    }
  }

  const sendCode = (event?: FormEvent) => {
    event?.preventDefault()
    const address = sentTo ?? email.trim()
    if (waitingForCheck) return
    void run(async () => {
      try {
        await requestCode(address, lang, token)
      } finally {
        // A token works once: ask for a new one for the next code.
        if (checkNeeded) setRound((n) => n + 1)
      }
      setSentTo(address)
      setCode('')
    })
  }

  const signIn = (event: FormEvent) => {
    event.preventDefault()
    if (sentTo) void run(() => verifyCode(sentTo, code))
  }

  return (
    <section className="panel" aria-labelledby="account-title">
      <h2 id="account-title">{title ?? t.accountTitle}</h2>
      {sentTo ? (
        <>
          <p role="status">✉️ {t.codeSent(sentTo)}</p>
          <form className="login-form" onSubmit={signIn}>
            <label>
              <span className="visually-hidden">{t.code}</span>
              <input
                className="code-input"
                required
                autoComplete="one-time-code"
                inputMode="numeric"
                pattern="[0-9 ]{6,7}"
                maxLength={7}
                placeholder="000000"
                value={code}
                onChange={(event) => setCode(event.target.value)}
              />
            </label>
            <button type="submit" className="button" disabled={busy}>
              {busy ? t.signingIn : t.signIn}
            </button>
          </form>
          <p className="login-links">
            <button
              type="button"
              className="text-button"
              disabled={busy || waitingForCheck}
              onClick={() => sendCode()}
            >
              {t.newCode}
            </button>
            <button
              type="button"
              className="text-button"
              disabled={busy}
              onClick={() => {
                setSentTo(null)
                setError(null)
              }}
            >
              {t.otherEmail}
            </button>
          </p>
        </>
      ) : (
        <>
          <p className="muted">{pitch ?? t.accountPitch}</p>
          <form className="login-form" onSubmit={sendCode}>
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
            <button type="submit" className="button" disabled={busy || waitingForCheck}>
              {busy ? t.sending : t.sendCode}
            </button>
          </form>
          <p className="muted small">
            {t.signInTerms}
            <a href={paths.terms}>{t.terms.toLowerCase()}</a>
            {t.and}
            <a href={paths.privacy}>{t.privacy.toLowerCase()}</a>.
          </p>
        </>
      )}
      {checkNeeded && (
        <>
          <RobotCheck lang={lang} round={round} onToken={setToken} />
          {token === null && !busy && <p className="muted small">{t.robotCheckWaiting}</p>}
        </>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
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

function accountError(t: Strings, error: unknown): string {
  if (error instanceof AccountError) {
    if (error.status === 422) return t.invalidEmail
    if (error.status === 429) return t.tooManyCodes
    if (error.field === 'turnstile') return t.robotCheckFailed
    if (error.status === 502) return t.mailFailed
    if (error.status === 400 && error.attemptsLeft != null) return t.wrongCode(error.attemptsLeft)
    if (error.status === 410) return t.codeExpired
  }
  return t.accountUnreachable
}
