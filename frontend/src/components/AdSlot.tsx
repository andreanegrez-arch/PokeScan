// A banner place (see ads.ts): shown only with ads on, ads due
// (scanCounter.ts) and an ad unit set for this place. If AdSense has no ad
// for it, or an ad blocker stops it, nothing is left on the page.
import { useEffect, useRef, useState } from 'react'
import { adsQueue, useAdsStatus } from '../ads'
import { useLang } from '../i18n'
import type { AdsConfig } from '../publicConfig'
import { REWARD_SCANS, grantReward, useAdsDue } from '../scanCounter'

type Place = 'result' | 'card' | 'batch'

/** Give it a `key` that changes with the page (e.g. the card id): each ad unit is filled once. */
export function AdSlot({ place }: { place: Place }) {
  const ads = useAdsStatus()
  const due = useAdsDue()
  if (typeof ads !== 'object' || !due) return null
  const slot = ads.config.slots[place]
  if (!slot) return null
  return (
    <>
      <AdUnit client={ads.config.client} slot={slot} />
      <RewardOffer config={ads.config} />
    </>
  )
}

function AdUnit({ client, slot }: { client: string; slot: string }) {
  const { t } = useLang()
  const unit = useRef<HTMLModElement>(null)
  const [unfilled, setUnfilled] = useState(false)

  useEffect(() => {
    const element = unit.current
    if (!element) return
    try {
      adsQueue().push({})
    } catch {
      setUnfilled(true)
      return
    }
    // AdSense marks the unit "unfilled" when it has no ad for it.
    const watch = new MutationObserver(() => {
      if (element.dataset.adStatus === 'unfilled') setUnfilled(true)
    })
    watch.observe(element, { attributes: true, attributeFilter: ['data-ad-status'] })
    return () => watch.disconnect()
  }, [])

  return (
    <aside className="ad-slot" hidden={unfilled} aria-label={t.adLabel}>
      <span className="ad-label">{t.adLabel}</span>
      <ins
        ref={unit}
        className="adsbygoogle"
        style={{ display: 'block' }}
        data-ad-client={client}
        data-ad-slot={slot}
        data-ad-format="auto"
        data-full-width-responsive="true"
      />
    </aside>
  )
}

type RewardedAd = {
  show: (done: (result: { status?: 'viewed' | 'dismissed' | 'error' } | null) => void) => void
}

/**
 * "Watch a short video: no ads for the next 10 scans". The button appears
 * only once AdSense has a rewarded ad ready (often there is none: then
 * nothing shows). The reward comes only if the video is watched to the end.
 */
function RewardOffer({ config }: { config: AdsConfig }) {
  const { t } = useLang()
  const slot = config.slots.rewarded
  const [ad, setAd] = useState<RewardedAd | null>(null)

  useEffect(() => {
    if (!slot) return
    let current = true
    try {
      // As in AdSense > Ads > By ad unit > Rewarded ads: a slot of format
      // "rewarded" whose callback gets the ad when it is ready (null: none).
      // Check against the code AdSense gives when the unit is made.
      adsQueue().push({
        params: {
          google_ad_slot: slot,
          google_ad_format: 'rewarded',
          google_ad_loaded_callback: (rewarded: RewardedAd | null) => {
            if (current && rewarded) setAd(rewarded)
          },
        },
      })
    } catch {
      // No rewarded ads now: the offer stays hidden.
    }
    return () => {
      current = false
    }
  }, [slot])

  if (!ad) return null
  return (
    <button
      type="button"
      className="reward-offer"
      onClick={() => {
        const shown = ad
        setAd(null)
        shown.show((result) => {
          if (result?.status === 'viewed') grantReward()
        })
      }}
    >
      {t.rewardOffer(REWARD_SCANS)}
    </button>
  )
}
