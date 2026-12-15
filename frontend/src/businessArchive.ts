// Cardoscope Business: the shop's archive, backups and restores (the PHP
// service behind /account/business, see account/src/biz/archive.php).
import { request } from './account'

const ACCOUNT_URL: string = import.meta.env.VITE_ACCOUNT_URL ?? '/account'

export type ArchiveFile = {
  number: number
  folder: string
  folder_label: string
  kind: string
  title: string
  file_name: string
  version: number
  replaces: number | null
  replaced_by: number | null
  mime: string
  size: number
  sha256: string
  for_staff: boolean
  created_at: number
  retain_until: string | null
  acks: number
  /** Staff members of the shop, for a file meant for them (how many should read it). */
  staff: number | null
  /** For the person asking: whether they confirmed reading it. */
  acked?: boolean
}

export type FileDetail = ArchiveFile & {
  versions: { number: number; version: number; created_at: number; deleted: boolean }[]
  readers: { email: string; acked_at: number | null }[] | null
}

export type Snapshot = { number: number; reason: string; import_id: string | null; products: number; copies: number; value_cost: number; at: number }
export type RestorePoint = { id: number; label: string; at: number }
export type BackupPlan = { every: 'mai' | 'settimana' | 'mese'; keep_last: number; last_run_at: number | null; last_error: string | null; automatic: boolean }

export type Restore = {
  number: number
  label: string
  status: 'anteprima' | 'in_corso' | 'fatto' | 'scartato'
  created_at: number
  done_at: number | null
  steps: number
  applied: number
  products: number
  copies_out: number
  copies_in: number
  prices: number
  fields: number
  short: { sku: string; name: string; copies: number }[]
  short_copies: number
  result: { copies_out: number; copies_in: number; already_gone: { sku: string; name: string; copies: number }[] }
  sample?: { sku: string; name: string; qty: number; what: string; when: number | null }[]
  price_sample?: { sku: string; name: string; from: number | null; to: number }[]
  finished?: boolean
}

export type RestorePage = {
  points: RestorePoint[]
  snapshots: Snapshot[]
  restores: Restore[]
  backups: ArchiveFile[]
  plan: BackupPlan
  documents: { doc: string; label: string; at: number }[]
  check: { ok: boolean; checked_at: number; differences: { sku: string; name: string; stock: number; moves: number }[] }
  /** Whether the shop's plan includes the import (Pro): needed to load a backup back. */
  import: boolean
}

export type RestoreTarget = { at: number } | { point: number } | { snapshot: number } | { doc: string }

export const listFiles = (q: { folder?: string; q?: string; all_versions?: boolean }) => {
  const query = new URLSearchParams()
  if (q.folder) query.set('folder', q.folder)
  if (q.q) query.set('q', q.q)
  if (q.all_versions) query.set('all_versions', '1')
  const text = query.toString()
  return request<{ files: ArchiveFile[]; folders: Record<string, string> }>('GET', `/business/files${text ? `?${text}` : ''}`)
}
export const fileDetail = (n: number) => request<FileDetail>('GET', `/business/files/${n}`)
export const uploadFile = (body: {
  folder: string
  kind?: string
  title: string
  file_name: string
  content: string
  for_staff?: boolean
  retain_until?: string | null
  replaces?: number | null
}) => request<ArchiveFile>('POST', '/business/files', body)
export const ackFile = (n: number) => request<ArchiveFile>('POST', `/business/files/${n}/ack`)
export const deleteFile = (n: number) => request<void>('DELETE', `/business/files/${n}`)

/** Downloads a file of the archive and hands it to the browser as a download. */
export async function downloadFile(file: Pick<ArchiveFile, 'number' | 'file_name'>) {
  const response = await fetch(`${ACCOUNT_URL}/business/files/${file.number}/download`, { credentials: 'same-origin' })
  if (!response.ok) throw new Error('Il file non si è scaricato: riprova.')
  const url = URL.createObjectURL(await response.blob())
  const link = document.createElement('a')
  link.href = url
  link.download = file.file_name
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export const restorePage = () => request<RestorePage>('GET', '/business/restore')
export const addRestorePoint = (label: string) => request<RestorePoint>('POST', '/business/restore-points', { label })
export const deleteRestorePoint = (id: number) => request<void>('DELETE', `/business/restore-points/${id}`)
export const takeSnapshot = () => request<Snapshot>('POST', '/business/snapshots')
export const previewRestore = (target: RestoreTarget) => request<Restore>('POST', '/business/restores', target)
export const applyRestore = (n: number) => request<Restore>('POST', `/business/restores/${n}/apply`)
export const discardRestore = (n: number) => request<Restore>('POST', `/business/restores/${n}/discard`)
export const makeBackup = () => request<ArchiveFile>('POST', '/business/backups')
export const backupToImport = (n: number) => request<{ id: string }>('POST', `/business/backups/${n}/import`)
export const saveBackupPlan = (plan: { every: BackupPlan['every']; keep_last: number }) => request<BackupPlan>('PUT', '/business/backup-plan', plan)
