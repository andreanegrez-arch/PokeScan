// Every game together, or the games chosen: the chips above the shop's
// inventory and overview. Several can be on at once, and their numbers add up.
import { GAME_LABEL } from '../businessOps'

const ORDER = ['pokemon', 'magic', 'yugioh', 'onepiece', 'dragonball']

/**
 * `games`: the games in the shop's stock with how many products of each have
 * copies; shown once there are two games (or a game is chosen). `value`: the
 * games chosen, [] for every game. Choosing every game in stock goes back to
 * "Tutti i giochi".
 */
export function BizGameFilter({ games, value, onChange }: { games: Record<string, number>; value: string[]; onChange: (games: string[]) => void }) {
  const ids = Object.keys(games).sort((a, b) => ORDER.indexOf(a) - ORDER.indexOf(b))
  if (ids.length < 2 && value.length === 0) return null
  const toggle = (id: string) => {
    const next = value.includes(id) ? value.filter((g) => g !== id) : [...value, id]
    const sorted = next.sort((a, b) => ORDER.indexOf(a) - ORDER.indexOf(b))
    onChange(ids.every((g) => sorted.includes(g)) && sorted.length === ids.length ? [] : sorted)
  }
  return (
    <div className="biz-games-wrap">
      <div className="bx-tabs biz-games" role="group" aria-label="Giochi">
        <button type="button" aria-pressed={value.length === 0} onClick={() => onChange([])}>
          Tutti i giochi
        </button>
        {ids.map((id) => (
          <button key={id} type="button" aria-pressed={value.includes(id)} onClick={() => toggle(id)}>
            {GAME_LABEL[id] ?? id}
            {games[id] ? <span className="inv-count">{games[id]}</span> : null}
          </button>
        ))}
      </div>
      {ids.length > 2 && <p className="muted small biz-games-hint">Tocca più giochi per vederli sommati.</p>}
    </div>
  )
}
