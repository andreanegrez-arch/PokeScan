import { Fragment, useEffect, type ReactNode } from 'react'
import { useLang } from '../i18n'
import { LEGAL } from '../legal'
import { useTitle } from '../router'

const URL_OR_EMAIL = /(https?:\/\/[^\s),;]+|[\w.+-]+@[\w-]+(?:\.[\w-]+)+)/g

/** Web and e-mail addresses in the text, as links. */
function linked(text: string): ReactNode {
  return text.split(URL_OR_EMAIL).map((part, index) => {
    if (index % 2 === 0) return <Fragment key={index}>{part}</Fragment>
    const external = part.startsWith('http')
    return (
      <a
        key={index}
        href={external ? part : `mailto:${part}`}
        target={external ? '_blank' : undefined}
        rel={external ? 'noopener noreferrer' : undefined}
      >
        {part}
      </a>
    )
  })
}

/** The privacy policy or the terms of use, in the app's language. */
export function LegalPage({ doc }: { doc: 'privacy' | 'terms' }) {
  const { lang, t } = useLang()
  const { title, updated, intro, sections } = LEGAL[doc][lang]
  useTitle(title)
  // Opened at a section (/terms#business): there, once the page is drawn.
  useEffect(() => {
    const id = decodeURIComponent(window.location.hash.slice(1))
    if (id) requestAnimationFrame(() => document.getElementById(id)?.scrollIntoView())
  }, [doc, lang])
  return (
    <article className="page narrow legal">
      <header>
        <h1>{title}</h1>
        <p className="muted small">{t.legalUpdated(updated)}</p>
      </header>
      <p>{linked(intro)}</p>
      {sections.map((section) => (
        <section key={section.title} id={section.id}>
          <h2>{section.title}</h2>
          {section.body.map((block, index) =>
            typeof block === 'string' ? (
              <p key={index}>{linked(block)}</p>
            ) : (
              <ul key={index}>
                {block.map((item) => (
                  <li key={item}>{linked(item)}</li>
                ))}
              </ul>
            ),
          )}
        </section>
      ))}
    </article>
  )
}
