// Every game together, or one: the chips above the shop's inventory and overview.
import { GAME_LABEL } from '../businessOps'

const ORDER = ['pokemon', 'magic', 'yugioh', 'onepiece', 'dragonball']

/**
 * `games`: the games in the shop's stock with how many products of each have
 * copies; shown once there are two games (or a game is chosen). `value`
 * 'tutti' is every game.
 */
export function BizGameFilter({ games, value, onChange }: { games: Record<string, number>; value: string; onChange: (game: string) => void }) {
  const ids = Object.keys(games).sort((a, b) => ORDER.indexOf(a) - ORDER.indexOf(b))
  if (ids.length < 2 && value === 'tutti') return null
  return (
    <div className="bx-tabs biz-games" role="tablist" aria-label="Gioco">
      <button type="button" role="tab" aria-selected={value === 'tutti'} onClick={() => onChange('tutti')}>
        Tutti i giochi
      </button>
      {ids.map((id) => (
        <button key={id} type="button" role="tab" aria-selected={value === id} onClick={() => onChange(id)}>
          {GAME_LABEL[id] ?? id}
          {games[id] ? <span className="inv-count">{games[id]}</span> : null}
        </button>
      ))}
    </div>
  )
}
