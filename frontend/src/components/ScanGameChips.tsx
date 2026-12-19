// Which game the card to scan is of: Pokémon or Magic. The scan reads each
// game's code where that game prints it.
import { SCAN_GAMES, type ScanGame } from '../api/client'
import { useLang } from '../i18n'

const KEY = 'cardoscope.scanGame'

/** The game chosen last time on this device (Pokémon if none, or no storage). */
export function lastScanGame(): ScanGame {
  try {
    const saved = localStorage.getItem(KEY)
    return (SCAN_GAMES as readonly string[]).includes(saved ?? '') ? (saved as ScanGame) : 'pokemon'
  } catch {
    return 'pokemon'
  }
}

function remember(game: ScanGame) {
  try {
    localStorage.setItem(KEY, game)
  } catch {
    // no storage (private browsing): the choice lasts for this page only
  }
}

export function ScanGameChips({ value, onChange, disabled }: { value: ScanGame; onChange: (game: ScanGame) => void; disabled?: boolean }) {
  const { t } = useLang()
  return (
    <>
      <div className="search-games scan-games" role="group" aria-label={t.scanGameLabel}>
        {SCAN_GAMES.map((game) => (
          <button key={game} type="button" className="search-game" aria-pressed={game === value} disabled={disabled} onClick={() => {
            remember(game)
            onChange(game)
          }}>
            {t.scanGameNames[game] ?? game}
          </button>
        ))}
      </div>
      {value === 'magic' && <p className="fine-print">{t.scanMagicNote}</p>}
    </>
  )
}
