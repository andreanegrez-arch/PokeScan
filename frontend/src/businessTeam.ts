// Cardoscope Business, the team: the staff's own page (figures, agenda,
// alerts from the boss, badges, "Chiama il capo") and the owner's Team page.
// Server side: account/src/biz/team.php.
import { request } from './account'
import type { Avatar } from './components/TeamAvatar'

export type TeamFigures = {
  cards: number
  scans: number
  sessions: number
  cards_per_hour: number | null
  orders: number
  revenue_cents: number
  margin_cents: number
  margin_pct: number | null
  shipments: number
  days: number
  overtime_minutes: number
  extra_tasks: number
  tasks_done: number
  yellow_cards: number
  red_cards: number
  coffees: number
}

export type AlertKind = 'giallo' | 'rosso' | 'pausa'
export type TeamAlert = { id: string; kind: AlertKind; note: string | null; created_at: number; until_at: number | null; seen: boolean }
export type TeamTask = { id: string; user_id: string; day: string; title: string; extra: boolean; done: boolean }
export type TeamBadge = { id: string; name: string; text: string; ironic: boolean; earned_at: number; new: boolean }
export type CallTopic = 'cliente' | 'problema' | 'agenda' | 'pausa' | 'altro'

export type TeamMe = {
  staff_no: number
  user_id: string
  role: 'owner' | 'staff'
  owner_email: string | null
  month: TeamFigures
  agenda: TeamTask[]
  alerts: TeamAlert[]
  red_until: number | null
  /** The trophy case: seen only by the person. */
  badges: TeamBadge[]
  badges_possible: number
  new_badges: string[]
  targets: TeamTarget[]
  topics: Record<CallTopic, string>
  ironic_badges: boolean
  avatar: Avatar
  avatar_parts: Record<keyof Avatar, string[]>
  boss: { email: string; avatar: Avatar } | null
  shop_recent_scans: number
  tasks_done_today: number
}

export type RankedMeasure = 'margin_cents' | 'cards' | 'cards_per_hour' | 'shipments' | 'tasks_done'

export type TeamMember = {
  user_id: string
  email: string
  role: 'owner' | 'staff'
  staff_no: number
  figures: TeamFigures
  red_until: number | null
  last_day: string | null
  avatar: Avatar
}

export type TargetMeasure = 'cards' | 'revenue_cents' | 'margin_cents' | 'orders' | 'shipments' | 'tasks_done' | 'cards_per_hour' | 'days'
/** A target with its bonus, set by the owner; progress per person (for the person: only their own). */
export type TeamTarget = {
  id: string
  user_id: string | null
  measure: TargetMeasure
  measure_name: string
  unit: string
  threshold: number
  from: string
  to: string
  bonus: string
  note: string | null
  state: 'futuro' | 'in_corso' | 'chiuso'
  progress: { user_id: string; value: number; reached: boolean; bonus_given_at: number | null }[]
}

export type TeamCall = { id: string; user_id: string; topic: CallTopic; topic_name: string; message: string | null; created_at: number; seen: boolean }

export type TeamOverview = {
  period: string
  members: TeamMember[]
  rankings: Record<RankedMeasure, { user_id: string; value: number }[]>
  calls: TeamCall[]
  agenda: TeamTask[]
  ironic_badges: boolean
  targets: TeamTarget[]
  target_measures: Record<TargetMeasure, { name: string; unit: string }>
  shop_recent_scans: number
  avatar_parts: Record<keyof Avatar, string[]>
}

export const teamMe = () => request<TeamMe>('GET', '/business/team/me')
export const seenAlert = (id: string) => request<void>('POST', `/business/team/alerts/${id}/seen`)
export const seenBadges = () => request<void>('POST', '/business/team/badges/seen')
export const tickTask = (id: string, done: boolean) => request<TeamTask>('POST', `/business/team/tasks/${id}/done`, { done })
export const callBoss = (topic: CallTopic, message: string) => request<{ id: string }>('POST', '/business/team/calls', { topic, message })

export type TeamNotifications = { count: number; alerts: number; badges: number; calls: number }
export const teamNotifications = () => request<TeamNotifications>('GET', '/business/team/notifications')
export const saveAvatar = (avatar: Avatar) => request<{ avatar: Avatar }>('PUT', '/business/team/me/avatar', { avatar })

export type MemberCard = {
  user_id: string
  email: string
  role: 'owner' | 'staff'
  staff_no: number
  since: number
  last_day: string | null
  avatar: Avatar
  targets: TeamTarget[]
  /** Only the month in progress: the Team deletes the months before at the start of every month. */
  month: TeamFigures
  red_until: number | null
}
export const memberCard = (userId: string) => request<MemberCard>('GET', `/business/team/members/${encodeURIComponent(userId)}`)

export const teamOverview = (period: string) => request<TeamOverview>('GET', `/business/team?period=${encodeURIComponent(period)}`)
export const sendAlert = (userId: string, kind: AlertKind, note: string) =>
  request<TeamAlert>('POST', '/business/team/alerts', { user_id: userId, kind, note })
export const addTask = (userId: string, day: string, title: string, extra: boolean) =>
  request<TeamTask>('POST', '/business/team/tasks', { user_id: userId, day, title, extra })
export const deleteTask = (id: string) => request<void>('DELETE', `/business/team/tasks/${id}`)
export const addOvertime = (userId: string, day: string, minutes: number, note: string) =>
  request<void>('POST', '/business/team/overtime', { user_id: userId, day, minutes, note })
export const seenCall = (id: string) => request<void>('POST', `/business/team/calls/${id}/seen`)
export const addTarget = (t: { user_id: string | null; measure: TargetMeasure; threshold: string; from: string; to: string; bonus: string; note?: string }) =>
  request<TeamTarget>('POST', '/business/team/targets', t)
export const deleteTarget = (id: string) => request<void>('DELETE', `/business/team/targets/${id}`)
export const targetBonus = (id: string, userId: string, given: boolean) =>
  request<TeamTarget>('POST', `/business/team/targets/${id}/bonus`, { user_id: userId, given })
export const setIronicBadges = (on: boolean) => request<{ ironic_badges: boolean }>('PUT', '/business/team/settings', { ironic_badges: on })

/** Today in Italy, as the server counts days (YYYY-MM-DD). */
export function todayInItaly(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Rome', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}
