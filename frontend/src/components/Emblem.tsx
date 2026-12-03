/**
 * Cardoscope's emblem: a card inside a scanner's frame.
 * Drawn here, no official artwork. Colors come from the theme (--emblem-*).
 */
export function Emblem({ className }: { className?: string }) {
  return (
    <svg className={`emblem${className ? ` ${className}` : ''}`} viewBox="0 0 64 64" aria-hidden="true">
      <rect className="emblem-card" x="17" y="10" width="30" height="44" rx="4" />
      <rect className="emblem-art" x="22" y="15" width="20" height="16" rx="2" />
      <path className="emblem-line" d="M22 38h20M22 44h13" />
      <path className="emblem-frame" d="M5 18V5h13M46 5h13v13M59 46v13H46M18 59H5V46" />
    </svg>
  )
}
