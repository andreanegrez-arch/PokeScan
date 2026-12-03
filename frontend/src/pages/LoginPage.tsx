import { useEffect, useState } from 'react'
import { AccountError, checkSession, verifyToken } from '../account'
import { useLang } from '../i18n'
import { navigate, paths, useTitle } from '../router'

/** The link from the e-mail: signs in, merges the collections, then shows them. */
export function LoginPage({ token }: { token: string }) {
  const { t } = useLang()
  useTitle(t.loginTitle)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let current = true
    verifyToken(token).then(
      // replace: the used token doesn't stay in the history.
      () => current && navigate(paths.collection, { replace: true }),
      (failure) => {
        if (!current) return
        setError(failure instanceof AccountError && failure.status === 410 ? t.loginExpired : t.accountUnreachable)
        // Maybe already signed in on this device, with another link.
        void checkSession()
      },
    )
    return () => {
      current = false
    }
  }, [token, t])

  return (
    <section className="page narrow">
      <h1>{t.loginTitle}</h1>
      {error ? (
        <>
          <p className="error" role="alert">
            {error}
          </p>
          <a className="button" href={paths.collection}>
            {t.navCollection}
          </a>
        </>
      ) : (
        <p className="muted">{t.signingIn}</p>
      )}
    </section>
  )
}
