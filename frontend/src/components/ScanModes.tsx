import { useLang } from '../i18n'
import { paths } from '../router'

/** The two ways to scan, at the top of both scan pages: one card with its condition, or many at once. */
export function ScanModes({ current }: { current: 'single' | 'quick' }) {
  const { t } = useLang()
  const modes = [
    { key: 'single', href: paths.scan, title: t.modeSingle, text: t.modeSingleText },
    { key: 'quick', href: paths.quick, title: t.modeQuick, text: t.modeQuickText },
  ] as const
  return (
    <nav className="scan-modes" aria-label={t.modesLabel}>
      {modes.map((mode) => (
        <a key={mode.key} href={mode.href} aria-current={mode.key === current ? 'page' : undefined}>
          <b>{mode.title}</b>
          <span>{mode.text}</span>
        </a>
      ))}
    </nav>
  )
}
