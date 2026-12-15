// Cardoscope Business, the team: the staff's desk (own number, figures,
// today's agenda, the boss's alerts, badges, "Chiama il capo") and the
// owner's Team panel (figures and rankings, alerts, agenda, overtime, calls).
// Avatars, the shop map and the animations come on top of these panels.
import { useEffect, useState, type FormEvent } from 'react'
import { AccountError } from '../account'
import type { Shop } from '../business'
import { useBusinessStrings } from '../businessStrings'
import { AvatarEditor, AvatarFigure, BadgeClip, ShopMap, TeamFormation, type Scene } from '../components/TeamAvatar'
import {
  addOvertime,
  addTarget,
  addTask,
  deleteTarget,
  targetBonus,
  callBoss,
  saveAvatar,
  deleteTask,
  memberCard,
  seenAlert,
  seenBadges,
  seenCall,
  sendAlert,
  setIronicBadges,
  teamMe,
  teamOverview,
  tickTask,
  todayInItaly,
  type AlertKind,
  type CallTopic,
  type MemberCard,
  type RankedMeasure,
  type TeamFigures,
  type TeamMe,
  type TeamOverview,
  type TargetMeasure,
  type TeamTarget,
} from '../businessTeam'

const it = {
  deskTitle: 'La mia giornata',
  staffNo: (n: number) => `Staff n. ${n}`,
  staffNoHint: 'Il tuo numero nel negozio: il titolare ti riconosce da questo.',
  boss: (email: string) => `Capo: ${email}`,
  agendaTitle: 'Agenda di oggi',
  agendaEmpty: 'Niente in agenda oggi.',
  extra: 'extra per il capo',
  monthTitle: 'I miei numeri del mese',
  badgesTitle: 'Il mio medagliere',
  badgesPrivate: (have: number, of: number) => `${have} badge su ${of} questo mese · lo vedi solo tu: non il titolare, non i colleghi. A inizio mese si riparte da zero.`,
  targetsTitle: 'I miei obiettivi',
  targetsEmpty: 'Nessun obiettivo per ora: li fissa il titolare, con il loro bonus.',
  targetOf: (v: string, t: string) => `${v} su ${t}`,
  targetReached: 'Raggiunto',
  bonusGiven: 'Bonus dato',
  targetState: { futuro: 'Inizia il', in_corso: 'Fino al', chiuso: 'Chiuso il' } as Record<string, string>,
  team: 'Tutto lo staff',
  badgesEmpty: 'Ancora nessun badge: il primo arriva a 100 carte scansionate.',
  newBadge: (names: string) => `Nuovo badge: ${names}!`,
  ok: 'Ok',
  alerts: {
    giallo: 'Cartellino giallo dal capo',
    rosso: 'Cartellino rosso dal capo',
    pausa: 'Il capo dice: prenditi un caffè, fai pausa ☕',
  } as Record<AlertKind, string>,
  redUntil: (time: string) => `Cartellino rosso: sei fuori da classifica e badge fino alle ${time}.`,
  callBoss: 'Chiama il capo',
  topic: 'Argomento',
  message: 'Messaggio (facoltativo)',
  send: 'Manda',
  cancel: 'Annulla',
  called: 'Il capo ha ricevuto la tua chiamata.',
  figures: {
    cards: 'Carte scansionate',
    cards_per_hour: 'Carte l’ora',
    sessions: 'Sessioni aperte',
    orders: 'Vendite',
    revenue_cents: 'Incassato',
    margin_cents: 'Margine',
    shipments: 'Spedizioni',
    days: 'Giorni in negozio',
    overtime_minutes: 'Straordinari',
    tasks_done: 'Compiti fatti',
  },
  teamButton: 'Team',
  teamTitle: 'Team',
  thisMonth: 'Questo mese',
  thisYear: 'Quest’anno',
  calls: 'Chiamate dallo staff',
  callsEmpty: 'Nessuna chiamata.',
  seen: 'Visto',
  members: 'Persone',
  owner: 'titolare',
  red: 'rosso',
  yellowCard: 'Giallo',
  redCard: 'Rosso',
  coffee: 'Caffè',
  confirmRed: (who: string) => `Cartellino rosso a ${who}? Per 24 ore resta fuori da classifica e badge (può continuare a lavorare).`,
  alertSent: (who: string) => `Avviso mandato a ${who}.`,
  rankings: 'Classifiche',
  rankingNames: {
    margin_cents: 'Margine sulle vendite',
    cards: 'Carte scansionate',
    cards_per_hour: 'Velocità (carte l’ora, almeno 100 carte)',
    shipments: 'Spedizioni',
    tasks_done: 'Compiti dell’agenda',
  } as Record<RankedMeasure, string>,
  nobody: 'Ancora nessuno.',
  assign: 'Agenda e straordinari',
  who: 'Chi',
  task: 'Compito',
  extraTask: 'Task extra per il capo (vale i badge ironici)',
  addTask: 'Aggiungi in agenda',
  minutes: 'Minuti di straordinario',
  note: 'Nota',
  addOvertime: 'Registra straordinario',
  saved: 'Fatto.',
  todayAgenda: 'Agenda di oggi del negozio',
  remove: 'Togli',
  ironic: 'Badge ironici (Mozzo, Sguattero, Spugna, Lecchino d’oro, Caffeinomane, Ammonito)',
  shopIdle: 'Il negozio è fermo da mezz’ora: nessuna carta scansionata.',
  shopBusy: (n: number) => `Ultima mezz’ora: ${n} carte scansionate in negozio.`,
  privacy:
    'Ogni persona vede i propri numeri e il proprio medagliere; tu vedi i numeri di tutti e gli obiettivi, non i badge. I numeri vengono dal lavoro fatto nell’app (scansioni, vendite, spedizioni, giorni in negozio). Informa il tuo staff di come li usi (c’è un modello di informativa).',
  targets: 'Obiettivi e bonus',
  targetsHint: 'Fissi tu quando e come: chi, che cosa conta, quanto, in quali giorni del mese e quale bonus. La persona vede il suo obiettivo e a che punto è. Un obiettivo sta dentro un mese: a inizio mese il Team riparte da zero.',
  targetWho: 'Per chi',
  targetMeasure: 'Che cosa conta',
  targetThreshold: 'Quanto',
  targetFrom: 'Dal',
  targetTo: 'Al',
  targetBonus: 'Bonus',
  targetBonusHint: 'Buono da 50 €, mezza giornata libera…',
  addTarget: 'Aggiungi obiettivo',
  targetsNone: 'Nessun obiettivo.',
  giveBonus: 'Segna bonus dato',
  undoBonus: 'Annulla',
  medalsPrivate: 'Il medagliere di questa persona lo vede solo lei.',
  error: 'Qualcosa non è andato: riprova.',
  talk: 'Parla col capo',
  you: 'Tu',
  bossLabel: 'Il capo',
  formation: 'La formazione',
  card: 'Scheda',
  cardTitle: (n: number) => `Scheda dello staff n. ${n}`,
  since: 'Nel negozio dal',
  lastDay: 'Ultimo giorno in negozio',
  role: 'Ruolo',
  personTargets: 'Obiettivi',
  noDiscipline: 'I numeri del Team servono a organizzare il lavoro e, se il negozio vuole, a dare premi. Non si possono usare per contestazioni o sanzioni disciplinari.',
  monthOnly: 'Il Team mostra solo il mese in corso. A inizio mese (se l’1 è festivo, alle 19 del primo giorno lavorativo) cancella i dati dei mesi prima; presenze, straordinari e bonus restano nel riepilogo mensile in Archivio › Documenti › Personale.',
  cards: 'Cartellini ricevuti',
  close: 'Chiudi',
}

const en: typeof it = {
  deskTitle: 'My day',
  staffNo: (n: number) => `Staff no. ${n}`,
  staffNoHint: 'Your number in the shop: the owner knows you by it.',
  boss: (email: string) => `Boss: ${email}`,
  agendaTitle: 'Today’s agenda',
  agendaEmpty: 'Nothing on the agenda today.',
  extra: 'extra for the boss',
  monthTitle: 'My month',
  badgesTitle: 'My trophy case',
  badgesPrivate: (have: number, of: number) => `${have} of ${of} badges this month · only you see this: not the owner, not your colleagues. It starts again at the start of each month.`,
  targetsTitle: 'My targets',
  targetsEmpty: 'No target for now: the owner sets them, with their bonus.',
  targetOf: (v: string, t: string) => `${v} of ${t}`,
  targetReached: 'Reached',
  bonusGiven: 'Bonus given',
  targetState: { futuro: 'Starts on', in_corso: 'Until', chiuso: 'Closed on' } as Record<string, string>,
  team: 'All the staff',
  badgesEmpty: 'No badge yet: the first comes at 100 cards scanned.',
  newBadge: (names: string) => `New badge: ${names}!`,
  ok: 'OK',
  alerts: {
    giallo: 'Yellow card from the boss',
    rosso: 'Red card from the boss',
    pausa: 'The boss says: grab a coffee, take a break ☕',
  },
  redUntil: (time: string) => `Red card: you are out of rankings and badges until ${time}.`,
  callBoss: 'Call the boss',
  topic: 'Topic',
  message: 'Message (optional)',
  send: 'Send',
  cancel: 'Cancel',
  called: 'The boss got your call.',
  figures: {
    cards: 'Cards scanned',
    cards_per_hour: 'Cards an hour',
    sessions: 'Sessions opened',
    orders: 'Sales',
    revenue_cents: 'Taken',
    margin_cents: 'Margin',
    shipments: 'Shipments',
    days: 'Days in the shop',
    overtime_minutes: 'Overtime',
    tasks_done: 'Tasks done',
  },
  teamButton: 'Team',
  teamTitle: 'Team',
  thisMonth: 'This month',
  thisYear: 'This year',
  calls: 'Calls from the staff',
  callsEmpty: 'No calls.',
  seen: 'Seen',
  members: 'People',
  owner: 'owner',
  red: 'red',
  yellowCard: 'Yellow',
  redCard: 'Red',
  coffee: 'Coffee',
  confirmRed: (who: string) => `Red card to ${who}? For 24 hours they are out of rankings and badges (they can keep working).`,
  alertSent: (who: string) => `Alert sent to ${who}.`,
  rankings: 'Rankings',
  rankingNames: {
    margin_cents: 'Margin on sales',
    cards: 'Cards scanned',
    cards_per_hour: 'Speed (cards an hour, 100 cards at least)',
    shipments: 'Shipments',
    tasks_done: 'Agenda tasks',
  },
  nobody: 'Nobody yet.',
  assign: 'Agenda and overtime',
  who: 'Who',
  task: 'Task',
  extraTask: 'Extra task for the boss (counts for the ironic badges)',
  addTask: 'Add to the agenda',
  minutes: 'Overtime minutes',
  note: 'Note',
  addOvertime: 'Record overtime',
  saved: 'Done.',
  todayAgenda: 'The shop’s agenda today',
  remove: 'Remove',
  ironic: 'Ironic badges (Mozzo, Sguattero, Spugna, Lecchino d’oro, Caffeinomane, Ammonito)',
  shopIdle: 'The shop has been still for half an hour: no card scanned.',
  shopBusy: (n: number) => `Last half hour: ${n} cards scanned in the shop.`,
  privacy:
    'Everyone sees their own figures and their own trophy case; you see everybody’s figures and the targets, not the badges. Figures come from the work done in the app (scans, sales, shipments, days in the shop). Tell your staff how you use them (there is a notice template).',
  targets: 'Targets and bonuses',
  targetsHint: 'You set them when and how you like: who, what counts, how much, on which days of the month and which bonus. The person sees their target and how far they are. A target stays within one month: the Team starts again at the start of each month.',
  targetWho: 'For',
  targetMeasure: 'What counts',
  targetThreshold: 'How much',
  targetFrom: 'From',
  targetTo: 'To',
  targetBonus: 'Bonus',
  targetBonusHint: '€50 voucher, half a day off…',
  addTarget: 'Add target',
  targetsNone: 'No target.',
  giveBonus: 'Mark bonus given',
  undoBonus: 'Undo',
  medalsPrivate: 'Only this person sees their trophy case.',
  error: 'Something went wrong: try again.',
  talk: 'Talk to the boss',
  you: 'You',
  bossLabel: 'The boss',
  formation: 'The line-up',
  card: 'Card',
  cardTitle: (n: number) => `Staff no. ${n} card`,
  since: 'In the shop since',
  lastDay: 'Last day in the shop',
  role: 'Role',
  personTargets: 'Targets',
  noDiscipline: 'Team figures are for organizing work and, if the shop wishes, for rewards. They cannot be used for disciplinary charges or sanctions.',
  monthOnly: 'The Team shows only the month in progress. At the start of the month (if the 1st is a holiday, at 7 pm of the first working day) it deletes the months before; presence, overtime and bonuses stay in the monthly summary in Archive › Documents › Personal.',
  cards: 'Cards received',
  close: 'Close',
}

function useTeamStrings() {
  const { lang } = useBusinessStrings()
  return { s: lang === 'en' ? en : it, lang }
}

function euro(cents: number, lang: string) {
  return (cents / 100).toLocaleString(lang === 'en' ? 'en-GB' : 'it-IT', { style: 'currency', currency: 'EUR' })
}

function hours(minutes: number) {
  return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}m`
}

function figureValue(key: keyof TeamFigures, f: TeamFigures, lang: string): string {
  const value = f[key]
  if (value === null) return '–'
  if (key === 'revenue_cents' || key === 'margin_cents') return euro(value, lang)
  if (key === 'overtime_minutes') return hours(value)
  return value.toLocaleString(lang === 'en' ? 'en-GB' : 'it-IT')
}

const SHOWN_FIGURES: (keyof TeamFigures)[] = [
  'cards', 'cards_per_hour', 'sessions', 'orders', 'revenue_cents', 'margin_cents', 'shipments', 'days', 'overtime_minutes', 'tasks_done',
]

function clock(seconds: number, lang: string) {
  return new Date(seconds * 1000).toLocaleTimeString(lang === 'en' ? 'en-GB' : 'it-IT', { hour: '2-digit', minute: '2-digit' })
}

// ---------------------------------------------------------------- the staff's desk

export function StaffDesk({ shop }: { shop: Shop }) {
  const { s, lang } = useTeamStrings()
  const [me, setMe] = useState<TeamMe | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [calling, setCalling] = useState(false)
  const [topic, setTopic] = useState<CallTopic>('cliente')
  const [message, setMessage] = useState('')
  const [notice, setNotice] = useState<string | null>(null)
  const [celebrate, setCelebrate] = useState(false)
  const [clipDone, setClipDone] = useState(false)

  async function load() {
    try {
      setMe(await teamMe())
      setError(null)
    } catch {
      setError(s.error)
    }
  }

  useEffect(() => {
    void load()
    // Alerts from the boss arrive while the page is open.
    const timer = window.setInterval(() => void load(), 60_000)
    return () => window.clearInterval(timer)
  }, [shop.id])

  async function act(action: () => Promise<unknown>) {
    try {
      await action()
      await load()
    } catch {
      setError(s.error)
    }
  }

  // The boss cheers for a few seconds when a task is ticked.
  function cheer() {
    setCelebrate(true)
    window.setTimeout(() => setCelebrate(false), 4000)
  }

  async function onCall(event: FormEvent) {
    event.preventDefault()
    try {
      await callBoss(topic, message)
      setCalling(false)
      setMessage('')
      setNotice(s.called)
    } catch (failure) {
      setError(failure instanceof AccountError && failure.status === 429 ? failure.message : s.error)
    }
  }

  if (!me) return error ? <p className="error">{error}</p> : null

  const unseen = me.alerts.filter((a) => !a.seen)
  const fresh = me.badges.filter((b) => b.new)
  const scene: Scene = celebrate ? 'cheer' : me.shop_recent_scans === 0 ? 'watch' : 'idle'

  return (
    <section id="team-desk" className="panel biz-card team-desk" aria-labelledby="team-desk-title">
      <div className="panel-head">
        <h2 id="team-desk-title">{s.deskTitle}</h2>
        <span className="badge biz-badge-staff" title={s.staffNoHint}>
          {s.staffNo(me.staff_no)}
        </span>
      </div>
      {me.owner_email && <p className="small muted">{s.boss(me.owner_email)}</p>}
      <ShopMap
        boss={me.boss ? { avatar: me.boss.avatar, label: `${s.bossLabel} · ${me.boss.email}` } : null}
        people={[{ id: me.user_id, avatar: me.avatar, label: s.you, scene: celebrate ? 'cheer' : 'idle' }]}
        scene={scene}
        lang={lang}
        onBoss={() => setCalling(true)}
        talkLabel={s.talk}
      />
      <AvatarEditor
        avatar={me.avatar}
        parts={me.avatar_parts}
        lang={lang}
        onSave={async (avatar) => {
          await saveAvatar(avatar)
          await load()
        }}
      />

      {unseen.map((alert) => (
        <div key={alert.id} className={`team-alert team-alert-${alert.kind}`} role="alert">
          <strong>{s.alerts[alert.kind]}</strong>
          {alert.note && <span> · {alert.note}</span>}
          <button type="button" className="button secondary small" onClick={() => void act(() => seenAlert(alert.id))}>
            {s.ok}
          </button>
        </div>
      ))}
      {me.red_until && <p className="team-alert team-alert-rosso small">{s.redUntil(clock(me.red_until, lang))}</p>}
      {fresh.length > 0 && !clipDone && (
        <BadgeClip
          names={fresh.map((b) => b.name)}
          boss={me.boss?.avatar ?? null}
          lang={lang}
          onClose={() => {
            setClipDone(true)
            void act(seenBadges).then(() => setClipDone(false))
          }}
        />
      )}

      <h3>{s.agendaTitle}</h3>
      {me.agenda.length === 0 ? (
        <p className="small muted">{s.agendaEmpty}</p>
      ) : (
        <ul className="team-agenda">
          {me.agenda.map((task) => (
            <li key={task.id}>
              <label>
                <input
                  type="checkbox"
                  checked={task.done}
                  onChange={(event) => {
                    const done = event.target.checked
                    if (done) cheer()
                    void act(() => tickTask(task.id, done))
                  }}
                />
                <span className={task.done ? 'done' : undefined}>{task.title}</span>
                {task.extra && <span className="badge team-extra">{s.extra}</span>}
              </label>
            </li>
          ))}
        </ul>
      )}

      <h3>{s.monthTitle}</h3>
      <dl className="team-figures">
        {SHOWN_FIGURES.map((key) => (
          <div key={key}>
            <dt>{s.figures[key as keyof typeof s.figures]}</dt>
            <dd>{figureValue(key, me.month, lang)}</dd>
          </div>
        ))}
      </dl>

      <h3>{s.targetsTitle}</h3>
      {me.targets.length === 0 ? <p className="small muted">{s.targetsEmpty}</p> : <TargetList targets={me.targets} />}

      <h3>{s.badgesTitle}</h3>
      <p className="small muted">{s.badgesPrivate(me.badges.length, me.badges_possible)}</p>
      {me.badges.length === 0 ? (
        <p className="small muted">{s.badgesEmpty}</p>
      ) : (
        <ul className="team-badges">
          {me.badges.map((badge) => (
            <li key={badge.id} title={badge.text} className={badge.ironic ? 'ironic' : undefined}>
              {badge.name}
            </li>
          ))}
        </ul>
      )}

      {calling ? (
        <form className="team-call" onSubmit={onCall}>
          <label className="biz-field">
            {s.topic}
            <select value={topic} onChange={(event) => setTopic(event.target.value as CallTopic)}>
              {(Object.keys(me.topics) as CallTopic[]).map((key) => (
                <option key={key} value={key}>
                  {me.topics[key]}
                </option>
              ))}
            </select>
          </label>
          <label className="biz-field">
            {s.message}
            <textarea value={message} maxLength={1000} rows={3} onChange={(event) => setMessage(event.target.value)} />
          </label>
          <div className="team-actions">
            <button type="submit" className="primary">
              {s.send}
            </button>
            <button type="button" className="text-button" onClick={() => setCalling(false)}>
              {s.cancel}
            </button>
          </div>
        </form>
      ) : (
        <button type="button" className="button secondary" onClick={() => setCalling(true)}>
          📞 {s.callBoss}
        </button>
      )}
      {notice && <p className="small" role="status">{notice}</p>}
      {error && <p className="error">{error}</p>}
    </section>
  )
}

// ---------------------------------------------------------------- the owner's Team panel

/** The owner's card of one person: avatar, who they are in the shop, targets, figures (not their trophy case). */
function MemberCardView({ userId, onClose }: { userId: string; onClose: () => void }) {
  const { s, lang } = useTeamStrings()
  const [card, setCard] = useState<MemberCard | null>(null)
  const [failed, setFailed] = useState(false)
  useEffect(() => {
    setCard(null)
    memberCard(userId).then(setCard).catch(() => setFailed(true))
  }, [userId])
  const date = (seconds: number) =>
    new Date(seconds * 1000).toLocaleDateString(lang === 'en' ? 'en-GB' : 'it-IT', { day: 'numeric', month: 'long', year: 'numeric' })
  if (failed) return <p className="error">{s.error}</p>
  if (!card) return null
  const shown: (keyof TeamFigures)[] = ['cards', 'cards_per_hour', 'orders', 'margin_cents', 'shipments', 'days', 'overtime_minutes', 'tasks_done']
  return (
    <section className="member-card" aria-labelledby="member-card-title">
      <div className="member-card-head">
        <AvatarFigure avatar={card.avatar} scene={card.targets.some((t) => t.progress[0]?.reached) && !card.red_until ? 'cheer' : 'idle'} size={110} title={card.email} />
        <div>
          <h3 id="member-card-title">{s.cardTitle(card.staff_no)}</h3>
          <dl className="member-card-facts">
            <div><dt>Email</dt><dd>{card.email}</dd></div>
            <div><dt>{s.role}</dt><dd>{card.role === 'owner' ? s.owner : 'staff'}</dd></div>
            <div><dt>{s.since}</dt><dd>{date(card.since)}</dd></div>
            <div><dt>{s.lastDay}</dt><dd>{card.last_day ?? '–'}</dd></div>
            <div><dt>{s.cards}</dt><dd>🟨 {card.month.yellow_cards} · 🟥 {card.month.red_cards} · ☕ {card.month.coffees}</dd></div>
          </dl>
          {card.red_until && <p className="team-alert team-alert-rosso small">{s.redUntil(clock(card.red_until, lang))}</p>}
        </div>
        <button type="button" className="text-button member-card-close" onClick={onClose}>
          {s.close}
        </button>
      </div>
      <h4>🎯 {s.personTargets}</h4>
      {card.targets.length === 0 ? <p className="small muted">{s.targetsNone}</p> : <TargetList targets={card.targets} />}
      <p className="small muted">🔒 {s.medalsPrivate}</p>
      <div className="member-card-figures">
        <div>
          <h4>{s.thisMonth}</h4>
          <dl className="team-figures">
            {shown.map((f) => (
              <div key={f}>
                <dt>{s.figures[f as keyof typeof s.figures]}</dt>
                <dd>{figureValue(f, card.month, lang)}</dd>
              </div>
            ))}
          </dl>
        </div>
      </div>
    </section>
  )
}

export function TeamButton({ open, onToggle }: { open: boolean; onToggle: () => void }) {
  const { s } = useTeamStrings()
  return (
    <button type="button" className={`button ${open ? 'primary' : 'secondary'} small`} aria-expanded={open} onClick={onToggle}>
      👥 {s.teamButton}
    </button>
  )
}

export function TeamPanel({ shop }: { shop: Shop }) {
  const { s, lang } = useTeamStrings()
  const today = todayInItaly()
  const period = today.slice(0, 7)  // the Team keeps only the month in progress
  const [team, setTeam] = useState<TeamOverview | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [who, setWho] = useState('')
  const [title, setTitle] = useState('')
  const [extra, setExtra] = useState(false)
  const [minutes, setMinutes] = useState('')
  const [note, setNote] = useState('')
  const [cardOf, setCardOf] = useState<string | null>(null)

  async function load() {
    try {
      const found = await teamOverview(period)
      setTeam(found)
      setError(null)
      if (!who) setWho(found.members.find((m) => m.role === 'staff')?.user_id ?? '')
    } catch {
      setError(s.error)
    }
  }

  useEffect(() => {
    void load()
  }, [shop.id, period])

  async function act(action: () => Promise<unknown>, done?: string) {
    setNotice(null)
    try {
      await action()
      if (done) setNotice(done)
      await load()
    } catch (failure) {
      setError(failure instanceof AccountError && failure.status === 422 && failure.message ? failure.message : s.error)
    }
  }

  if (!team) return error ? <p className="error">{error}</p> : null

  const name = (userId: string) => {
    const member = team.members.find((m) => m.user_id === userId)
    return member ? `n. ${member.staff_no} · ${member.email}` : userId
  }
  const staff = team.members.filter((m) => m.role === 'staff')

  function onAlert(userId: string, kind: AlertKind) {
    if (kind === 'rosso' && !window.confirm(s.confirmRed(name(userId)))) return
    void act(() => sendAlert(userId, kind, ''), s.alertSent(name(userId)))
  }

  function onTask(event: FormEvent) {
    event.preventDefault()
    if (!who || !title.trim()) return
    void act(async () => {
      await addTask(who, today, title.trim(), extra)
      setTitle('')
      setExtra(false)
    }, s.saved)
  }

  function onOvertime(event: FormEvent) {
    event.preventDefault()
    const value = Number(minutes)
    if (!who || !Number.isInteger(value) || value < 1) return
    void act(async () => {
      await addOvertime(who, today, value, note)
      setMinutes('')
      setNote('')
    }, s.saved)
  }

  return (
    <section id="team-panel" className="panel biz-card team-panel" aria-labelledby="team-title">
      <div className="panel-head">
        <h2 id="team-title">{s.teamTitle}</h2>
        <span className="team-period small muted">{s.thisMonth}</span>
      </div>
      <p className="small muted">🗓️ {s.monthOnly}</p>
      <p className="small muted">🤝 {s.noDiscipline}</p>
      <p className="small muted">{team.shop_recent_scans === 0 ? s.shopIdle : s.shopBusy(team.shop_recent_scans)}</p>

      <h3>{s.formation}</h3>
      <TeamFormation
        members={team.members.map((m) => ({
          id: m.user_id,
          avatar: m.avatar,
          label: `n. ${m.staff_no}${m.role === 'owner' ? ` · ${s.owner}` : ''}`,
          owner: m.role === 'owner',
          cheer: team.targets.some((t) => t.progress.some((p) => p.user_id === m.user_id && p.reached)),
          red: m.red_until !== null,
        }))}
      />
      {(() => {
        const mine = team.members.find((m) => m.role === 'owner')
        return mine ? (
          <AvatarEditor
            avatar={mine.avatar}
            parts={team.avatar_parts}
            lang={lang}
            onSave={async (avatar) => {
              await saveAvatar(avatar)
              await load()
            }}
          />
        ) : null
      })()}

      <h3>{s.calls}</h3>
      {team.calls.length === 0 ? (
        <p className="small muted">{s.callsEmpty}</p>
      ) : (
        <ul className="team-calls">
          {team.calls.slice(0, 8).map((call) => (
            <li key={call.id} className={call.seen ? 'seen' : undefined}>
              <strong>{call.topic_name}</strong> · {name(call.user_id)} · {clock(call.created_at, lang)}
              {call.message && <p className="small">{call.message}</p>}
              {!call.seen && (
                <button type="button" className="text-button" onClick={() => void act(() => seenCall(call.id))}>
                  {s.seen}
                </button>
              )}
            </li>
          ))}
        </ul>
      )}

      <h3>{s.members}</h3>
      <div className="table-scroll">
        <table className="team-table">
          <thead>
            <tr>
              <th>n.</th>
              <th>Email</th>
              {(['cards', 'cards_per_hour', 'margin_cents', 'shipments', 'days', 'overtime_minutes'] as (keyof TeamFigures)[]).map((key) => (
                <th key={key}>{s.figures[key as keyof typeof s.figures]}</th>
              ))}
              <th />
            </tr>
          </thead>
          <tbody>
            {team.members.map((member) => (
              <tr key={member.user_id}>
                <td>{member.staff_no}</td>
                <td>
                  <button type="button" className="text-button member-link" onClick={() => setCardOf(cardOf === member.user_id ? null : member.user_id)} title={s.card}>
                    {member.email}
                  </button>
                  {member.role === 'owner' && <span className="small muted"> ({s.owner})</span>}
                  {member.red_until && <span className="badge team-red"> {s.red}</span>}
                </td>
                {(['cards', 'cards_per_hour', 'margin_cents', 'shipments', 'days', 'overtime_minutes'] as (keyof TeamFigures)[]).map((key) => (
                  <td key={key}>{figureValue(key, member.figures, lang)}</td>
                ))}
                <td className="team-row-actions">
                  {member.role === 'staff' && (
                    <>
                      <button type="button" className="button small team-yellow" onClick={() => onAlert(member.user_id, 'giallo')}>
                        🟨 {s.yellowCard}
                      </button>
                      <button type="button" className="button small team-redbtn" onClick={() => onAlert(member.user_id, 'rosso')}>
                        🟥 {s.redCard}
                      </button>
                      <button type="button" className="button small secondary" onClick={() => onAlert(member.user_id, 'pausa')}>
                        ☕ {s.coffee}
                      </button>
                    </>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {cardOf && <MemberCardView userId={cardOf} onClose={() => setCardOf(null)} />}

      <h3>{s.rankings}</h3>
      <div className="team-rankings">
        {(Object.keys(s.rankingNames) as RankedMeasure[]).map((measure) => (
          <div key={measure}>
            <h4>{s.rankingNames[measure]}</h4>
            {team.rankings[measure].length === 0 ? (
              <p className="small muted">{s.nobody}</p>
            ) : (
              <ol>
                {team.rankings[measure].slice(0, 3).map((entry) => (
                  <li key={entry.user_id}>
                    {name(entry.user_id)} ·{' '}
                    {measure === 'margin_cents' ? euro(entry.value, lang) : entry.value.toLocaleString(lang === 'en' ? 'en-GB' : 'it-IT')}
                  </li>
                ))}
              </ol>
            )}
          </div>
        ))}
      </div>

      {staff.length > 0 && (
        <>
          <h3>{s.assign}</h3>
          <label className="biz-field">
            {s.who}
            <select value={who} onChange={(event) => setWho(event.target.value)}>
              {staff.map((member) => (
                <option key={member.user_id} value={member.user_id}>
                  {name(member.user_id)}
                </option>
              ))}
            </select>
          </label>
          <form className="team-form" onSubmit={onTask}>
            <label className="biz-field grow">
              {s.task}
              <input value={title} maxLength={200} onChange={(event) => setTitle(event.target.value)} />
            </label>
            <label className="team-check">
              <input type="checkbox" checked={extra} onChange={(event) => setExtra(event.target.checked)} /> {s.extraTask}
            </label>
            <button type="submit" className="button secondary small" disabled={!title.trim()}>
              {s.addTask}
            </button>
          </form>
          <form className="team-form" onSubmit={onOvertime}>
            <label className="biz-field">
              {s.minutes}
              <input type="number" min={1} max={720} value={minutes} onChange={(event) => setMinutes(event.target.value)} />
            </label>
            <label className="biz-field grow">
              {s.note}
              <input value={note} maxLength={200} onChange={(event) => setNote(event.target.value)} />
            </label>
            <button type="submit" className="button secondary small" disabled={!minutes}>
              {s.addOvertime}
            </button>
          </form>
          <h4>{s.todayAgenda}</h4>
          <ul className="team-agenda">
            {team.agenda.map((task) => (
              <li key={task.id}>
                <span className={task.done ? 'done' : undefined}>
                  {name(task.user_id)}: {task.title}
                </span>
                {task.extra && <span className="badge team-extra">{s.extra}</span>}
                <button type="button" className="text-button" onClick={() => void act(() => deleteTask(task.id))}>
                  {s.remove}
                </button>
              </li>
            ))}
          </ul>
        </>
      )}

      <TargetsBox team={team} name={name} onChanged={load} />

      <label className="team-check">
        <input type="checkbox" checked={team.ironic_badges} onChange={(event) => void act(() => setIronicBadges(event.target.checked))} /> {s.ironic}
      </label>
      <p className="small muted">{s.privacy}</p>
      {notice && <p className="small" role="status">{notice}</p>}
      {error && <p className="error">{error}</p>}
    </section>
  )
}

/** Targets with their bonus and progress. One person: their own bar; the owner: one bar per person. */
function TargetList({ targets, name, onBonus }: {
  targets: TeamTarget[]
  name?: (userId: string) => string
  onBonus?: (t: TeamTarget, userId: string, given: boolean) => void
}) {
  const { s, lang } = useTeamStrings()
  const bare = (t: TeamTarget, v: number) => (t.measure.endsWith('_cents') ? euro(v, lang) : v.toLocaleString(lang === 'en' ? 'en-GB' : 'it-IT'))
  const show = (t: TeamTarget, v: number) => (t.measure.endsWith('_cents') ? euro(v, lang) : `${bare(t, v)} ${t.unit}`)
  const day = (d: string) => new Date(d + 'T12:00:00').toLocaleDateString(lang === 'en' ? 'en-GB' : 'it-IT', { day: 'numeric', month: 'short' })
  return (
    <ul className="team-targets">
      {targets.map((t) => (
        <li key={t.id} className={`team-target team-target-${t.state}`}>
          <div className="team-target-head">
            <strong>{t.measure_name}: {show(t, t.threshold)}</strong>
            <span className="team-target-bonus">🎁 {t.bonus}</span>
          </div>
          <p className="small muted">
            {day(t.from)} – {day(t.to)} · {s.targetState[t.state]} {day(t.state === 'futuro' ? t.from : t.to)}
            {name && <> · {t.user_id ? name(t.user_id) : s.team}</>}
            {t.note && <> · {t.note}</>}
          </p>
          {t.progress.map((p) => (
            <div key={p.user_id} className="team-target-row">
              {name && t.progress.length > 1 && <span className="team-target-who">{name(p.user_id)}</span>}
              <span className="team-target-bar" role="img" aria-label={s.targetOf(bare(t, p.value), show(t, t.threshold))}>
                <span style={{ width: `${Math.min(100, Math.round((p.value / t.threshold) * 100))}%` }} className={p.reached ? 'done' : undefined} />
              </span>
              <span className="small">{s.targetOf(bare(t, p.value), show(t, t.threshold))}</span>
              {p.reached && <span className="badge team-reached">{p.bonus_given_at ? s.bonusGiven : s.targetReached}</span>}
              {onBonus && p.reached && (
                <button type="button" className="text-button small" onClick={() => onBonus(t, p.user_id, !p.bonus_given_at)}>
                  {p.bonus_given_at ? s.undoBonus : s.giveBonus}
                </button>
              )}
            </div>
          ))}
        </li>
      ))}
    </ul>
  )
}

/** The owner's targets: the form and the list with everybody's progress. */
function TargetsBox({ team, name, onChanged }: { team: TeamOverview; name: (userId: string) => string; onChanged: () => void }) {
  const { s } = useTeamStrings()
  const today = todayInItaly()
  const end = new Date(Number(today.slice(0, 4)), Number(today.slice(5, 7)), 0)
  const monthEnd = `${today.slice(0, 7)}-${String(end.getDate()).padStart(2, '0')}`
  const [form, setForm] = useState({ who: '', measure: 'cards' as TargetMeasure, threshold: '', from: today.slice(0, 8) + '01', to: monthEnd, bonus: '' })
  const [error, setError] = useState<string | null>(null)
  const staff = team.members.filter((m) => m.role === 'staff')
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    try {
      await addTarget({ user_id: form.who || null, measure: form.measure, threshold: form.threshold, from: form.from, to: form.to, bonus: form.bonus })
      setForm({ ...form, threshold: '', bonus: '' })
      setError(null)
      onChanged()
    } catch (err) {
      setError((err as { message?: string }).message ?? s.error)
    }
  }
  return (
    <>
      <h3>🎯 {s.targets}</h3>
      <p className="small muted">{s.targetsHint}</p>
      <form className="team-target-form" onSubmit={submit}>
        <label className="biz-field">{s.targetWho}
          <select value={form.who} onChange={(e) => setForm({ ...form, who: e.target.value })}>
            <option value="">{s.team}</option>
            {staff.map((m) => <option key={m.user_id} value={m.user_id}>{name(m.user_id)}</option>)}
          </select>
        </label>
        <label className="biz-field">{s.targetMeasure}
          <select value={form.measure} onChange={(e) => setForm({ ...form, measure: e.target.value as TargetMeasure })}>
            {(Object.keys(team.target_measures) as TargetMeasure[]).map((k) => <option key={k} value={k}>{team.target_measures[k].name}</option>)}
          </select>
        </label>
        <label className="biz-field">{s.targetThreshold} ({team.target_measures[form.measure]?.unit})
          <input required inputMode="decimal" value={form.threshold} onChange={(e) => setForm({ ...form, threshold: e.target.value })} />
        </label>
        <label className="biz-field">{s.targetFrom}<input type="date" required value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} /></label>
        <label className="biz-field">{s.targetTo}<input type="date" required value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} /></label>
        <label className="biz-field grow">{s.targetBonus}
          <input required maxLength={120} placeholder={s.targetBonusHint} value={form.bonus} onChange={(e) => setForm({ ...form, bonus: e.target.value })} />
        </label>
        <button type="submit" className="button small">{s.addTarget}</button>
      </form>
      {error && <p className="error">{error}</p>}
      {team.targets.length === 0 ? <p className="small muted">{s.targetsNone}</p> : (
        <TargetList targets={team.targets} name={name}
          onBonus={(t, userId, given) => { void targetBonus(t.id, userId, given).then(onChanged).catch(() => setError(s.error)) }} />
      )}
      {team.targets.length > 0 && (
        <p className="small">
          {team.targets.map((t) => (
            <button key={t.id} type="button" className="text-button small" onClick={() => { void deleteTarget(t.id).then(onChanged) }}>
              {s.remove} “{t.bonus}”
            </button>
          ))}
        </p>
      )}
    </>
  )
}
