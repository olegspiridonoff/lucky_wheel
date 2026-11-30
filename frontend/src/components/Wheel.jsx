import { useMemo, useRef } from 'react';
import { iconForName } from './prizeIcons.jsx';

/**
 * Колесо фортуны (SVG).
 * props:
 *  - segments: [{id, name, color}]
 *  - rotation: текущий угол поворота колеса в градусах (анимируется через CSS transition)
 *  - spinning: идёт ли кручение
 *  - onSpinEnd: колбэк по окончании анимации
 */
export default function Wheel({ segments = [], rotation = 0, spinning = false, onSpinEnd }) {
  const size = 560;
  const cx = size / 2;
  const cy = size / 2;
  const r = 258;
  const n = Math.max(segments.length, 1);
  const segAngle = 360 / n;
  const timer = useRef(null);

  // Сегмент i занимает сектор [i*segAngle, (i+1)*segAngle], измеренный от
  // верхнего указателя (12 часов) по часовой стрелке. Указатель фиксирован сверху.
  const paths = useMemo(() => {
    return segments.map((s, i) => {
      const a0 = ((i * segAngle - 90) * Math.PI) / 180;
      const a1 = (((i + 1) * segAngle - 90) * Math.PI) / 180;
      const x0 = cx + r * Math.cos(a0), y0 = cy + r * Math.sin(a0);
      const x1 = cx + r * Math.cos(a1), y1 = cy + r * Math.sin(a1);
      const large = segAngle > 180 ? 1 : 0;
      return {
        d: `M${cx},${cy} L${x0.toFixed(2)},${y0.toFixed(2)} A${r},${r} 0 ${large} 1 ${x1.toFixed(2)},${y1.toFixed(2)} Z`,
        midDeg: i * segAngle + segAngle / 2, // центр сегмента от указателя
        seg: s,
      };
    });
  }, [segments, segAngle]);

  const handleAnimEnd = () => {
    clearTimeout(timer.current);
    timer.current = setTimeout(() => !spinning && onSpinEnd?.(), 0);
  };

  return (
    <div className="wheel-wrap">
      {/* Указатель (стрелка сверху) */}
      <div className="wheel-pointer" aria-hidden />

      <svg
        viewBox={`0 0 ${size} ${size}`}
        className="wheel-svg"
        style={{
          transform: `rotate(${rotation}deg)`,
          transition: spinning ? 'transform 5.2s cubic-bezier(0.12, 0.72, 0.06, 1)' : 'none',
        }}
        onTransitionEnd={handleAnimEnd}
      >
        {/* Внешний ободок с лампочками */}
        <circle cx={cx} cy={cy} r={r + 20} fill="#1b1e3a" stroke="#f5c542" strokeWidth="4" />
        {Array.from({ length: 24 }).map((_, i) => {
          const a = (i * 15 * Math.PI) / 180;
          return (
            <circle
              key={i}
              cx={cx + (r + 12) * Math.cos(a - Math.PI / 2)}
              cy={cy + (r + 12) * Math.sin(a - Math.PI / 2)}
              r="5"
              fill={i % 2 ? '#fff6d6' : '#f5c542'}
              className={spinning ? 'bulb blink' : 'bulb'}
            />
          );
        })}

        {paths.map(({ d, seg, midDeg }, i) => {
          const Icon = iconForName(seg.name);
          const labelR = r * 0.62;
          const iconR = r * 0.85;
          const rot = midDeg; // поворот от 12 часов по часовой
          return (
            <g key={seg.id ?? i}>
              <path d={d} fill={seg.color || '#6C5CE7'} stroke="#12142b" strokeWidth="2" />
              {/* Иконка приза */}
              <g
                transform={`translate(${cx}, ${cy}) rotate(${rot}) translate(0, ${-iconR}) rotate(${-rot})`}
              >
                <g transform="translate(-16,-16) scale(0.5)" style={{ color: 'rgba(255,255,255,.92)' }}>
                  <Icon />
                </g>
              </g>
              {/* Название по радиусу */}
              <text
                transform={`translate(${cx}, ${cy}) rotate(${rot}) translate(0, ${-labelR})`}
                textAnchor="middle"
                className="wheel-label"
                dy="0.32em"
              >
                {shorten(seg.name)}
              </text>
            </g>
          );
        })}

        {/* Центр — логотип KRZMI */}
        <circle cx={cx} cy={cy} r="52" fill="#12142b" stroke="#f5c542" strokeWidth="3" />
        <text x={cx} y={cy - 4} textAnchor="middle" className="wheel-logo">KRZMI</text>
        <text x={cx} y={cy + 18} textAnchor="middle" className="wheel-logo-sub">мерч завода</text>
      </svg>
    </div>
  );
}

/** Сокращаем длинные названия для сегмента */
function shorten(name, max = 16) {
  if (!name) return '';
  return name.length <= max ? name : name.slice(0, max - 1) + '…';
}

/**
 * Вычисляет итоговый угол поворота, чтобы сегмент segmentIndex остановился
 * под указателем сверху. Добавляет несколько полных оборотов и небольшой
 * случайный сдвиг внутри сектора (не ближе 12% к границам).
 */
export function computeStopAngle(segmentIndex, segCount, currentRotation) {
  const segAngle = 360 / Math.max(segCount, 1);
  const center = segmentIndex * segAngle + segAngle / 2;
  const jitter = (Math.random() * 0.76 - 0.38) * segAngle; // ±38% сектора
  const targetMod = ((360 - center - jitter) % 360 + 360) % 360;
  const turns = 6 + Math.floor(Math.random() * 3); // 6–8 оборотов
  const base = Math.ceil(currentRotation / 360) * 360;
  return base + turns * 360 + targetMod;
}
