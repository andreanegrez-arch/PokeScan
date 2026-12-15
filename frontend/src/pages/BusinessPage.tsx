// Cardoscope Business: the shop's home. Sign in, create or join a shop, then
// its plan, its scanning sessions and its staff (see business.ts).
import { useEffect, useState, type FormEvent } from 'react'
import { AccountError, useAccount } from '../account'
import {
  acceptInvite,
  createShop,
  fetchGames,
  inviteMember,
  leaveShop,
  listMembers,
  listSessions,
  openSession,
  removeMember,
  useBusiness,
  type BizSession,
  type GameInfo,
  type Invite,
  type Member,
  type Shop,
} from '../business'
import { useBusinessStrings, type BusinessStrings } from '../businessStrings'
import { AccountPanel } from '../components/AccountPanel'
import { BUSINESS_TERMS_VERSION } from '../legal'
import { navigate, paths, useTitle } from '../router'
import { StaffDesk, TeamButton, TeamPanel } from './BusinessTeam'
import { teamNotifications } from '../businessTeam'
import { NotificationBell } from '../components/TeamAvatar'

/** What to tell the user about a failed call. */
export function businessError(b: BusinessStrings, error: unknown): string {
  if (error instanceof AccountError) {
    if (error.status === 402) return b.errors.plan
    if (error.field === 'shop') return b.errors.shop
    if (error.field === 'code') return b.errors.code
    if (error.status === 422 && error.message) return error.message
  }
  return b.errors.generic
}

/** The invite code carried by an invite e-mail's link (/business?invito=123456), if any. */
function inviteFromLink(): string {
  const found = new URLSearchParams(window.location.search).get('invito') ?? ''
  return /^\d{6}$/.test(found) ? found : ''
}

/** The address without the invite code, once used. */
function forgetInviteLink() {
  const url = new URL(window.location.href)
  url.searchParams.delete('invito')
  window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)
}

function formatDate(lang: string, seconds: number) {
  return new Date(seconds * 1000).toLocaleDateString(lang === 'it' ? 'it-IT' : 'en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  })
}

export function BusinessPage() {
  const { b } = useBusinessStrings()
  useTitle(b.title, b.intro)
  const business = useBusiness()
  const account = useAccount()

  return (
    <section className="page biz">
      <header className="biz-hero">
        <p className="biz-kicker">{b.title}</p>
        <h1>{business.status === 'member' ? business.shop.name : b.title}</h1>
        {business.status !== 'member' && <p className="lead">{b.intro}</p>}
        {business.status === 'member' && (
          <nav className="bx-quick" aria-label="Gestione del negozio">
            <a href={paths.bizOverview}>Riepilogo</a>
            <a href={paths.bizSales}>Vendite</a>
            <a href={paths.bizInventory}>Inventario</a>
            <a href={paths.bizOrders()}>Ordini</a>
            <a href={paths.bizSocial}>Social</a>
            <a href={paths.bizProfile}>Profilo e collegamenti</a>
            <a href={paths.bizHelp()}>Help</a>
          </nav>
        )}
      </header>

      {business.status === 'checking' || account.status === 'checking' ? null : business.status === 'unavailable' ? (
        <p className="muted">{b.unavailable}</p>
      ) : business.status === 'signed-out' ? (
        <div className="panel biz-signin">
          <p>{inviteFromLink() ? b.signInForInvite : b.signInFirst}</p>
          <AccountPanel title={b.signInBoxTitle} pitch={b.signInBoxPitch} />
        </div>
      ) : business.status === 'no-shop' ? (
        <NoShop />
      ) : (
        <ShopHome shop={business.shop} />
      )}
    </section>
  )
}

function NoShop() {
  const { b } = useBusinessStrings()
  const [name, setName] = useState('')
  const [terms, setTerms] = useState(false)
  // Opened from the invite e-mail's link: the code is already there.
  const [code, setCode] = useState(inviteFromLink)
  const fromLink = code !== '' && code === inviteFromLink()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function run(action: () => Promise<unknown>) {
    setBusy(true)
    setError(null)
    try {
      await action()
    } catch (failure) {
      setError(businessError(b, failure))
    } finally {
      setBusy(false)
    }
  }

  function onCreate(event: FormEvent) {
    event.preventDefault()
    if (name.trim() && terms) void run(() => createShop(name.trim(), BUSINESS_TERMS_VERSION))
  }

  function onJoin(event: FormEvent) {
    event.preventDefault()
    if (code.trim())
      void run(async () => {
        await acceptInvite(code.trim())
        forgetInviteLink()
      })
  }

  return (
    <div className="biz-grid">
      <form className="panel biz-card" onSubmit={onCreate}>
        <h2>{b.createTitle}</h2>
        <p className="muted">{b.createText}</p>
        <label className="biz-field">
          {b.shopName}
          <input value={name} maxLength={80} onChange={(event) => setName(event.target.value)} required />
        </label>
        <label className="biz-terms">
          <input type="checkbox" checked={terms} onChange={(event) => setTerms(event.target.checked)} required />
          <span>
            {b.acceptTermsBefore}
            <a href={`${paths.terms}#business`} target="_blank" rel="noopener">
              {b.acceptTermsLink}
            </a>
            {b.acceptTermsAfter}
          </span>
        </label>
        <button type="submit" className="primary" disabled={busy || !name.trim() || !terms}>
          {b.create}
        </button>
      </form>
      <form className="panel biz-card" onSubmit={onJoin}>
        <h2>{b.joinTitle}</h2>
        <p className="muted">{fromLink ? b.joinFromLink : b.joinText}</p>
        <label className="biz-field">
          {b.inviteCode}
          <input
            value={code}
            inputMode="numeric"
            autoComplete="one-time-code"
            maxLength={6}
            onChange={(event) => setCode(event.target.value.replace(/\D/g, ''))}
            required
          />
        </label>
        <button type="submit" className="button secondary" disabled={busy || code.length !== 6}>
          {b.join}
        </button>
      </form>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </div>
  )
}

function ShopHome({ shop }: { shop: Shop }) {
  const { b } = useBusinessStrings()
  const [team, setTeam] = useState(false)
  const [waiting, setWaiting] = useState(0)
  const owner = shop.role === 'owner'

  // What is waiting (alerts and badges for the staff, calls for the owner), read every minute.
  useEffect(() => {
    let alive = true
    const read = () =>
      teamNotifications()
        .then((n) => alive && setWaiting(n.count))
        .catch(() => undefined)
    void read()
    const timer = window.setInterval(read, 60_000)
    return () => {
      alive = false
      window.clearInterval(timer)
    }
  }, [shop.id])

  function onBell() {
    if (owner) setTeam(true)
    window.setTimeout(() => document.getElementById(owner ? 'team-panel' : 'team-desk')?.scrollIntoView({ behavior: 'smooth' }), 50)
  }

  return (
    <>
      <p className="biz-role">
        <span className={`badge biz-badge-${shop.role}`}>{owner ? b.owner : b.staff}</span>
        <span className={`badge biz-plan-${shop.plan}`}>{b.planNames[shop.plan]}</span>
        {owner && <TeamButton open={team} onToggle={() => setTeam(!team)} />}
        <NotificationBell count={waiting} label={b.notifications} onClick={onBell} />
      </p>
      {owner && team && <TeamPanel shop={shop} />}
      <div className="biz-grid wide">
        <Sessions shop={shop} />
        <div className="biz-side">
          {!owner && <StaffDesk shop={shop} />}
          <PlanCard shop={shop} />
          <Staff shop={shop} />
        </div>
      </div>
    </>
  )
}

function PlanCard({ shop }: { shop: Shop }) {
  const { b, lang } = useBusinessStrings()
  const limits = shop.limits
  return (
    <section className="panel biz-card biz-plan" aria-labelledby="biz-plan-title">
      <div className="panel-head">
        <h2 id="biz-plan-title">{b.planTitle}</h2>
        <span className={`badge biz-plan-${shop.plan}`}>{b.planNames[shop.plan]}</span>
      </div>
      {shop.plan_until && <p className="small">{b.planUntil(formatDate(lang, shop.plan_until))}</p>}
      <ul className="biz-limits">
        <li>{b.limitMembers(limits.members)}</li>
        <li>{b.limitSessions(limits.open_sessions)}</li>
        <li>{b.limitItems(limits.items_per_session)}</li>
        <li>{b.limitExports(limits.exports)}</li>
      </ul>
      {shop.plan === 'free' && (
        <>
          <p className="small">{b.proPitch}</p>
          <button type="button" className="button secondary small" disabled>
            {b.proSoon}
          </button>
        </>
      )}
    </section>
  )
}

function Sessions({ shop }: { shop: Shop }) {
  const { b, lang } = useBusinessStrings()
  const [sessions, setSessions] = useState<BizSession[] | null>(null)
  const [games, setGames] = useState<GameInfo[]>([])
  const [name, setName] = useState('')
  const [game, setGame] = useState('pokemon')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let live = true
    listSessions()
      .then((found) => live && setSessions(found))
      .catch((failure) => live && setError(businessError(b, failure)))
    fetchGames().then((found) => live && setGames(found))
    return () => {
      live = false
    }
  }, [shop.id, b])

  async function onOpen(event: FormEvent) {
    event.preventDefault()
    if (!name.trim()) return
    setBusy(true)
    setError(null)
    try {
      const session = await openSession(name.trim(), game)
      navigate(paths.businessSession(session.id))
    } catch (failure) {
      setError(businessError(b, failure))
    } finally {
      setBusy(false)
    }
  }

  const gameName = (id: string) => games.find((g) => g.id === id)?.name ?? id

  return (
    <section className="panel biz-card biz-sessions" aria-labelledby="biz-sessions-title">
      <h2 id="biz-sessions-title">{b.sessionsTitle}</h2>
      <form className="biz-new-session" onSubmit={onOpen}>
        <label className="biz-field grow">
          {b.sessionName}
          <input
            value={name}
            maxLength={80}
            placeholder={b.sessionNamePlaceholder}
            onChange={(event) => setName(event.target.value)}
          />
        </label>
        <label className="biz-field">
          {b.game}
          <select value={game} onChange={(event) => setGame(event.target.value)}>
            {(games.length ? games : [{ id: 'pokemon', name: 'Pokémon', status: 'live' as const }]).map((g) => (
              <option key={g.id} value={g.id} disabled={g.status !== 'live'}>
                {g.status === 'live' ? g.name : `${g.name} (${b.comingSoon})`}
              </option>
            ))}
          </select>
        </label>
        <button type="submit" className="primary" disabled={busy || !name.trim()}>
          {b.newSession}
        </button>
      </form>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {sessions && sessions.length === 0 && <p className="muted">{b.sessionsEmpty}</p>}
      {sessions && sessions.length > 0 && (
        <ul className="biz-session-list">
          {sessions.map((session) => (
            <li key={session.id}>
              <a href={paths.businessSession(session.id)} className="biz-session-link">
                <span className="biz-session-name">{session.name}</span>
                <span className="small">
                  {gameName(session.game)} · {formatDate(lang, session.created_at)} · {b.lines(session.lines, session.cards)}
                </span>
              </a>
              <span className={`badge ${session.closed_at ? '' : 'biz-open'}`}>
                {session.closed_at ? b.closedShort : b.openShort}
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

function Staff({ shop }: { shop: Shop }) {
  const { b, lang } = useBusinessStrings()
  const [members, setMembers] = useState<Member[]>([])
  const [invites, setInvites] = useState<Invite[]>([])
  const [email, setEmail] = useState('')
  const [notice, setNotice] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const owner = shop.role === 'owner'
  // The plan's limit counts the people in the shop, owner included (the server checks it too).
  const limit = shop.limits.members
  const full = limit !== null && (members.length || shop.members) >= limit

  async function load() {
    try {
      const found = await listMembers()
      setMembers(found.members)
      setInvites(found.invites)
    } catch (failure) {
      setError(businessError(b, failure))
    }
  }

  useEffect(() => {
    void load()
  }, [shop.id])

  async function onInvite(event: FormEvent) {
    event.preventDefault()
    const to = email.trim()
    if (!to) return
    setBusy(true)
    setError(null)
    setNotice(null)
    try {
      await inviteMember(to, lang)
      setNotice(b.inviteSent(to))
      setEmail('')
      await load()
    } catch (failure) {
      setError(businessError(b, failure))
    } finally {
      setBusy(false)
    }
  }

  async function onRemove(member: Member) {
    if (!confirm(b.removeConfirm(member.email))) return
    try {
      await removeMember(member.user_id)
      await load()
    } catch (failure) {
      setError(businessError(b, failure))
    }
  }

  async function onLeave() {
    if (!confirm(b.leaveConfirm)) return
    try {
      await leaveShop()
    } catch (failure) {
      setError(businessError(b, failure))
    }
  }

  return (
    <section className="panel biz-card" aria-labelledby="biz-staff-title">
      <h2 id="biz-staff-title">{b.membersTitle}</h2>
      <ul className="biz-members">
        {members.map((member) => (
          <li key={member.user_id}>
            <span>{member.email}</span>
            <span className={`badge biz-badge-${member.role}`}>{member.role === 'owner' ? b.owner : b.staff}</span>
            {owner && member.role === 'staff' && (
              <button type="button" className="text-button" onClick={() => void onRemove(member)}>
                {b.remove}
              </button>
            )}
          </li>
        ))}
        {invites.map((invite) => (
          <li key={invite.email} className="muted small">
            {b.pendingInvite(invite.email)}
          </li>
        ))}
      </ul>
      {owner && full ? (
        <p className="small muted">{limit === 1 ? b.membersNeedPro : b.membersFull(limit ?? 0)}</p>
      ) : owner ? (
        <>
          <form className="biz-invite" onSubmit={onInvite}>
            <label className="biz-field grow">
              {b.inviteEmail}
              <input type="email" value={email} onChange={(event) => setEmail(event.target.value)} />
            </label>
            <button type="submit" className="button secondary small" disabled={busy || !email.trim()}>
              {b.invite}
            </button>
          </form>
          <p className="small muted">{b.inviteHint}</p>
        </>
      ) : (
        <button type="button" className="text-button" onClick={() => void onLeave()}>
          {b.leave}
        </button>
      )}
      {notice && (
        <p className="small" role="status">
          {notice}
        </p>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </section>
  )
}
