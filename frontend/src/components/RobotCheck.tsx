// Cloudflare Turnstile, the "not a robot" check on the sign-in form.
//
// The account service says whether it is on (GET /account/config gives the
// site key). Off: nothing is shown and no token is needed. On: Cloudflare's
// script is loaded only here, when the form is shown, and the widget usually
// passes by itself without asking anything.
import { useEffect, useRef, useState } from 'react'
import { request } from '../account'
import type { Lang } from '../api/client'

type Turnstile = {
  render: (element: HTMLElement, options: Record<string, unknown>) => string
  reset: (widget: string) => void
  remove: (widget: string) => void
}

declare global {
  interface Window {
    turnstile?: Turnstile
  }
}

const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'

let siteKey: Promise<string | null> | null = null
let script: Promise<Turnstile> | null = null

function getSiteKey(): Promise<string | null> {
  siteKey ??= request<{ turnstile_site_key: string | null }>('GET', '/config').then(
    (config) => config.turnstile_site_key,
    () => {
      siteKey = null // ask again next time
      return null
    },
  )
  return siteKey
}

function loadScript(): Promise<Turnstile> {
  script ??= new Promise((resolve, reject) => {
    const element = document.createElement('script')
    element.src = SCRIPT_URL
    element.async = true
    element.addEventListener('load', () =>
      window.turnstile ? resolve(window.turnstile) : reject(new Error('turnstile')),
    )
    element.addEventListener('error', () => {
      script = null
      element.remove()
      reject(new Error('turnstile'))
    })
    document.head.appendChild(element)
  })
  return script
}

/** Whether the check is on: null while asking the server. */
export function useRobotCheckNeeded(): boolean | null {
  const [needed, setNeeded] = useState<boolean | null>(null)
  useEffect(() => {
    let current = true
    void getSiteKey().then((key) => current && setNeeded(key !== null))
    return () => {
      current = false
    }
  }, [])
  return needed
}

/**
 * The widget. `onToken` gets the token, or null when it expires or fails.
 * Changing `round` asks for a new one: each token works for one request.
 */
export function RobotCheck({
  lang,
  round,
  onToken,
}: {
  lang: Lang
  round: number
  onToken: (token: string | null) => void
}) {
  const box = useRef<HTMLDivElement>(null)
  const widget = useRef<string | null>(null)
  const api = useRef<Turnstile | null>(null)
  const report = useRef(onToken)
  report.current = onToken

  useEffect(() => {
    let current = true
    void Promise.all([getSiteKey(), loadScript()]).then(
      ([key, turnstile]) => {
        if (!current || !key || !box.current) return
        api.current = turnstile
        widget.current = turnstile.render(box.current, {
          sitekey: key,
          language: lang,
          theme: 'auto',
          size: 'flexible',
          callback: (token: string) => report.current(token),
          'expired-callback': () => report.current(null),
          'error-callback': () => report.current(null),
        })
      },
      () => report.current(null),
    )
    return () => {
      current = false
      if (widget.current) api.current?.remove(widget.current)
      widget.current = null
    }
  }, [lang])

  useEffect(() => {
    if (round > 0 && widget.current) {
      report.current(null)
      api.current?.reset(widget.current)
    }
  }, [round])

  return <div className="robot-check" ref={box} />
}
