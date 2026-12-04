import { useEffect, useState } from 'react';
import { findPrizeImage } from '../lib/prizeImage.js';

/**
 * Оверлей выигрыша: увеличенная картинка приза в центре +
 * сверкающая надпись "Вы выиграли (название)!" и мелкий текст про менеджера.
 *
 * Картинка: сначала пробуем image_path / авто-подбор файла из public/prizes/
 * (prize-<id>.png или <slug>.jpg). Если файла нет — показываем фирменную
 * SVG-иконку приза.
 */
export default function WinOverlay({ prize, onClose }) {
  const [imgUrl, setImgUrl] = useState(null);

  useEffect(() => {
    let alive = true;
    setImgUrl(null);
    findPrizeImage(prize).then((url) => { if (alive) setImgUrl(url); });
    return () => { alive = false; };
  }, [prize]);

  const Icon = iconForName(prize.name);

  return (
    <div className="overlay" onClick={onClose}>
      <div className="win-card" onClick={(e) => e.stopPropagation()}>
        {/* Конфетти-искры */}
        {Array.from({ length: 18 }).map((_, i) => (
          <span key={i} className="spark" style={sparkStyle(i)} />
        ))}

        <div className="win-prize-img" style={{ borderColor: prize.color || '#f5c542' }}>
          {imgUrl ? (
            <img src={imgUrl} alt={prize.name} className="win-prize-photo" />
          ) : (
            <div style={{ color: prize.color || '#6C5CE7', width: 130, height: 130 }}>
              <Icon />
            </div>
          )}
        </div>

        <h2 className="win-title sparkle">
          Вы выиграли «{prize.name}»!
        </h2>

        <p className="win-note">
          Для уточнения условий и сроков получения приза с вами свяжется менеджер
        </p>

        {/* Длинное описание приза (заполняется в админке, вкладка «Призы») */}
        {prize.description ? (
          <p className="win-desc">{prize.description}</p>
        ) : null}

        <button className="btn btn-gold" onClick={onClose}>Отлично!</button>
      </div>
    </div>
  );
}

function sparkStyle(i) {
  const angle = (i / 18) * Math.PI * 2;
  const dist = 120 + Math.random() * 90;
  return {
    left: `calc(50% + ${Math.cos(angle) * dist}px)`,
    top: `calc(42% + ${Math.sin(angle) * dist}px)`,
    animationDelay: `${(i % 6) * 0.18}s`,
    background: i % 3 === 0 ? '#f5c542' : i % 3 === 1 ? '#ffffff' : '#b39dff',
  };
}

/* ---------- Иконки призов (fallback, если фото не загружено) ---------- */

const P = ({ d }) => <path d={d} />;

const wrap = (children) => (
  <svg viewBox="0 0 64 64" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
    {children}
  </svg>
);

export const ICONS = {
  robe: () => wrap(<P d="M22 8l10 8 10-8 8 6-4 10v30H18V26l-4-10zM32 18l-6 34h12z" opacity="0.95" />),
  towel: () => wrap(<P d="M14 10h30a6 6 0 010 12H20v32H14zm6 18h20v4H20zm0 8h20v4H20z" />),
  thermos: () => wrap(<P d="M26 6h12v6h-12zM24 14h16l2 8v30a4 4 0 01-4 4H26a4 4 0 01-4-4V22zM28 28h8v22h-8z" />),
  backpack: () => wrap(<P d="M22 12a10 10 0 0120 0v4h4a4 4 0 014 4v32a4 4 0 01-4 4H14a4 4 0 01-4-4V20a4 4 0 014-4h4zm4 0h12a6 6 0 00-12 0zm-4 16h20v14H22z" />),
  mug: () => wrap(<P d="M16 12h24v34a8 8 0 01-8 8h-8a8 8 0 01-8-8zM40 18h6a6 6 0 010 12h-6zM20 8c2-3 6-3 8 0m4 0c2-3 6-3 8 0" />),
  vest: () => wrap(<P d="M24 6l8 10 8-10 10 6-4 12 2 34H16l2-34-4-12zM32 20l-6 34h12z" />),
  shopper: () => wrap(<P d="M22 14a10 10 0 0120 0v4h6l2 38H14l2-38h6zm4 0h12a6 6 0 00-12 0z" />),
  panel: () => wrap(<P d="M10 10h44v44H10zm6 6v32h32V16zm6 22l7-10 5 6 5-8 6 12z" />),
  champagne: () => wrap(<P d="M8 24h48v28H8zm6-14h8v14h-8zm14-2h8v16h-8zm14 2h8v14h-8zM14 30h8v16h-8zm14-2h8v18h-8zm14 2h8v16h-8z" />),
  rifle: () => wrap(<P d="M4 26h40v6h-6l-2 10h-6l2-10H24l-4 8h-6l4-8H4zm44-6h12v4h-8l-2 6h-6l2-10zM14 32l-3 12h5l3-12z" />),
  percent: () => wrap(<P d="M14 14h10v10H14zm26 26h10v10H40zM12 52L52 12l4 3-40 40z" />),
  hoodie: () => wrap(<P d="M22 8l10 8 10-8 10 8-6 10v30H18V26L12 16zM32 18c-4 0-6 2-6 6v6h12v-6c0-4-2-6-6-6zm-4 20h8v10h-8z" />),
  gift: () => wrap(<P d="M10 26h44v30H10zM8 18h48v8H8zm20-8c-6 0-8 8 0 8zm8 0c6 0 8 8 0 8zM28 26v30m8-30v30" />),
};

export function iconForName(name = '') {
  const n = String(name).toLowerCase();
  if (n.includes('халат')) return ICONS.robe;
  if (n.includes('полотенц')) return ICONS.towel;
  if (n.includes('термокружк')) return ICONS.mug;
  if (n.includes('термос')) return ICONS.thermos;
  if (n.includes('рюкзак')) return ICONS.backpack;
  if (n.includes('безрукавк')) return ICONS.vest;
  if (n.includes('шоппер')) return ICONS.shopper;
  if (n.includes('панно')) return ICONS.panel;
  if (n.includes('шампанс') || n.includes('ящик')) return ICONS.champagne;
  if (n.includes('бутылочниц') || n.includes('ак-47')) return ICONS.rifle;
  if (n.includes('скидк') || n.includes('%')) return ICONS.percent;
  if (n.includes('худи')) return ICONS.hoodie;
  return ICONS.gift;
}
