// Public settings the app reads at start from the account service
// (GET /account/config): the Turnstile site key and the ads, both set in
// the server's .env, so they change without rebuilding the app.
import { request } from './account'

export type AdsConfig = {
  /** AdSense publisher id, "ca-pub-…". */
  client: string
  /** Ids of the ad units; null: no ad in that place. */
  slots: {
    result: string | null
    card: string | null
    batch: string | null
    rewarded: string | null
  }
  /** Test ads (not counted by AdSense). */
  test: boolean
}

export type PublicConfig = {
  turnstile_site_key: string | null
  ads: AdsConfig | null
}

const NONE: PublicConfig = { turnstile_site_key: null, ads: null }

let config: Promise<PublicConfig> | null = null

/** The settings; without an answer, everything off (asked again next time). */
export function getPublicConfig(): Promise<PublicConfig> {
  config ??= request<Partial<PublicConfig>>('GET', '/config').then(
    (answer) => ({ ...NONE, ...answer }),
    () => {
      config = null
      return NONE
    },
  )
  return config
}
