import { useEffect, useState, type FormEvent } from 'react'
import { searchCards } from '../api/client'
import { fetchGames, type GameInfo } from '../business'
import { CardTile } from '../components/CardTile'
import { errorMessage } from '../format'
import { useLang } from '../i18n'
import { navigate, paths, useTitle } from '../router'
import { useApi } from '../useApi'

const DEBOUNCE_MS = 300
const LIMIT = 60

/** Search by name or printed code. The query lives in the URL, so results can be shared. */
export function SearchPage({ query, game = 'pokemon' }: { query: string; game?: string }) {
  const { lang, t } = useLang()
  const [games, setGames] = useState<GameInfo[]>([])
  useEffect(() => {
    void fetchGames().then((all) => setGames(all.filter((g) => g.status === 'live')))
  }, [])
  const [text, setText] = useState(query)
  const [followed, setFollowed] = useState(query)
  useTitle(query.trim() || t.searchTitle)

  // The query changed from outside (back button, nav link): show it in the box.
  if (query !== followed) {
    setFollowed(query)
    setText(query)
  }

  // Typing updates the URL once the user pauses.
  useEffect(() => {
    if (text === query) return
    const timer = setTimeout(() => navigate(paths.search(text, game), { replace: true }), DEBOUNCE_MS)
    return () => clearTimeout(timer)
  }, [text, query, game])

  const q = query.trim()
  const { data, error, loading } = useApi(q.length >= 2 ? `${lang}|${game}|${q}` : null, (signal) =>
    searchCards(q, lang, LIMIT, signal, game),
  )

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    navigate(paths.search(text, game), { replace: true })
  }

  return (
    <section className="page">
      <h1>{t.searchTitle}</h1>
      <form role="search" className="search-form" onSubmit={handleSubmit}>
        {games.length > 1 && (
          <div className="search-games" role="group" aria-label={t.searchGame}>
            {games.map((g) => (
              <button
                key={g.id}
                type="button"
                className="search-game"
                aria-pressed={g.id === game}
                onClick={() => navigate(paths.search(text, g.id), { replace: true })}
              >
                {g.name}
              </button>
            ))}
          </div>
        )}
        <label htmlFor="search-input">{t.searchLabel}</label>
        <input
          id="search-input"
          type="search"
          value={text}
          placeholder={t.searchPlaceholderGame[game] ?? t.searchPlaceholder}
          autoComplete="off"
          spellCheck={false}
          autoFocus
          onChange={(event) => setText(event.target.value)}
        />
        <p className="fine-print">{t.searchHintGame[game] ?? t.searchHint}</p>
      </form>

      {q.length >= 2 && (
        <div className={loading && data ? 'stale' : undefined} aria-busy={loading}>
          {error ? (
            <p className="error" role="alert">
              {errorMessage(t, error)}
            </p>
          ) : !data ? (
            <p className="muted">{t.loading}</p>
          ) : (
            <>
              <p className="muted" aria-live="polite">
                {data.results.length === 0 ? t.noResults : t.results(data.results.length)}
                {data.code && ` · ${t.searchedAsCode(data.code.raw)}`}
              </p>
              <div className="tiles">
                {data.results.map((card) => (
                  <CardTile key={card.card_id} card={card} />
                ))}
              </div>
            </>
          )}
        </div>
      )}
    </section>
  )
}
