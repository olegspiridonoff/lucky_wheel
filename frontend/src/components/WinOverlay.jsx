import { iconForName } from './prizeIcons.jsx';

/**
 * Оверлей выигрыша: увеличенная картинка приза в центре +
 * сверкающая надпись "Вы выиграли (название)!" и мелкий текст про менеджера.
 */
export default function WinOverlay({ prize, onClose }) {
  const Icon = iconForName(prize.name);

  return (
    <div className="overlay" onClick={onClose}>
      <div className="win-card" onClick={(e) => e.stopPropagation()}>
        {/* Конфетти-искры */}
        {Array.from({ length: 18 }).map((_, i) => (
          <span key={i} className="spark" style={sparkStyle(i)} />
        ))}

        <div className="win-prize-img" style={{ borderColor: prize.color || '#f5c542' }}>
          <div style={{ color: prize.color || '#6C5CE7', width: 130, height: 130 }}>
            <Icon />
          </div>
        </div>

        <h2 className="win-title sparkle">
          Вы выиграли «{prize.name}»!
        </h2>

        <p className="win-note">
          Для уточнения условий и сроков получения приза с вами свяжется менеджер
        </p>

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
