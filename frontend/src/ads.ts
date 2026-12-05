// Google AdSense in the app. Everything here does nothing while the ads are
// off (ADS_ENABLED in the server's .env, see publicConfig.ts).
//
// - startAds(): loads AdSense's script once, at start. It also brings
//   Google's consent message (set up in AdSense > Privacy & messaging),
//   which must be shown before any ad.
// - Banners (components/AdSlot.tsx) appear only when scanCounter.ts says ads
//   are due, and never on a screen without content (AdSense rules): under a
//   scan's result, on a card's page, under the batch scan list.
// - Rewarded video (components/RewardOffer.tsx): only when the user chooses
//   it; watched to the end, it gives REWARD_SCANS scans without ads.
// - An ad blocker stopping the script: no ads and no empty boxes.
import { useEffect, useState } from 'react'
import { getPublicConfig, type AdsConfig } from './publicConfig'

type AdsQueue = unknown[] & { loaded?: boolean }

declare global {
  interface Window {
    adsbygoogle?: AdsQueue
    googlefc?: { callbackQueue?: unknown[]; showRevocationMessage?: () => void }
  }
}

/** 'off': no ads configured. 'blocked': the script didn't load (ad blocker, network). */
export type AdsStatus = 'checking' | 'off' | 'blocked' | { config: AdsConfig }

let status: AdsStatus = 'checking'
const listeners = new Set<(status: AdsStatus) => void>()

function setStatus(next: AdsStatus) {
  status = next
  listeners.forEach((listener) => listener(next))
}

let started = false

/** At start: reads the settings and, with ads on, loads AdSense's script. */
export function startAds() {
  if (started) return
  started = true
  void getPublicConfig().then((config) => {
    const ads = config.ads
    if (!ads || import.meta.env.DEV) {
      setStatus('off')
      return
    }
    const script = document.createElement('script')
    script.async = true
    script.crossOrigin = 'anonymous'
    script.src = `https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=${encodeURIComponent(ads.client)}`
    if (ads.test) script.dataset.adtest = 'on'
    script.addEventListener('error', () => setStatus('blocked'))
    document.head.appendChild(script)
    window.adsbygoogle = window.adsbygoogle || []
    setStatus({ config: ads })
  })
}

export function useAdsStatus(): AdsStatus {
  const [current, setCurrent] = useState(status)
  useEffect(() => {
    listeners.add(setCurrent)
    setCurrent(status)
    return () => {
      listeners.delete(setCurrent)
    }
  }, [])
  return current
}

/** AdSense's queue: what is pushed here runs when the script is ready. */
export function adsQueue(): AdsQueue {
  window.adsbygoogle = window.adsbygoogle || []
  return window.adsbygoogle
}

/** Opens Google's consent message again ("Privacy and cookie settings"). */
export function showPrivacyChoices() {
  window.googlefc = window.googlefc || {}
  window.googlefc.callbackQueue = window.googlefc.callbackQueue || []
  window.googlefc.callbackQueue.push(() => window.googlefc?.showRevocationMessage?.())
}
