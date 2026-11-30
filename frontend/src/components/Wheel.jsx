import { useEffect, useMemo, useRef } from 'react';

/**
 * Колесо фортуны (SVG).
 * props:
 *  - segments: [{id, name, color}]
 *  - rotation: текущий угол поворота колеса в градусах (анимируется через CSS transition)
 *  - spinning: идёт ли кручение
 *  - onSpinEnd: колбэк по окончании анимации
 */

const SIZE = 560;
const CX = SIZE / 2;
const CY = SIZE / 2;
const R = 234;            // радиус игровой зоны сегментов
const DECOR_R = 258;      // радиус декоративного обода с лампочками
const SPIN_MS = 5200;

// Палитра «шахматных» секторов: тёмно-фиолетовый / золотой
const DARK_FILL = 'url(#segDark)';
const GOLD_FILL = 'url(#segGold)';
const FALLBACK_COLORS = [DARK_FILL, GOLD_FILL];

export default function Wheel({ segments = [], rotation = 0, spinning = false, onSpinEnd }) {
  const n = Math.max(segments.length, 1);
  const segAngle = 360 / n;
  const calledRef = useRef(false);
  const timerRef = useRef(null);
  const pointerRef = useRef(null);

  const finish = () => {
    if (calledRef.current) return;
    calledRef.current = true;
    clearTimeout(timerRef.current);
    onSpinEnd?.();
  };

  // Сегмент i занимает сектор [i*segAngle, (i+1)*segAngle] от верхнего
  // указателя (12 часов) по часовой стрелке.
  const paths = useMemo(() => {
    return segments.map((s, i) => {
      const a0 = ((i * segAngle - 90) * Math.PI) / 180;
      const a1 = (((i + 1) * segAngle - 90) * Math.PI) / 180;
      const x0 = CX + R * Math.cos(a0), y0 = CY + R * Math.sin(a0);
      const x1 = CX + R * Math.cos(a1), y1 = CY + R * Math.sin(a1);
      const large = segAngle > 180 ? 1 : 0;
      return {
        d: `M${CX},${CY} L${x0.toFixed(2)},${y0.toFixed(2)} A${R},${R} 0 ${large} 1 ${x1.toFixed(2)},${y1.toFixed(2)} Z`,
        midDeg: i * segAngle + segAngle / 2,
        seg: s,
        i,
      };
    });
  }, [segments, segAngle]);

  // При старте кручения сбрасываем флаг и ставим страховочный таймер на случай,
  // если transitionend не выстрелит (фоновая вкладка, сбой анимации и т.п.)
  useMemo(() => {
    if (spinning) {
      calledRef.current = false;
      clearTimeout(timerRef.current);
      timerRef.current = setTimeout(finish, SPIN_MS + 700);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [spinning]);

  // «Отскоки» стрелки-указателя: колесо проходит сектор за сектором, и каждый
  // переход заставляет стрелку дёргаться. Моменты щелчков рассчитаны из реальной
  // кривой замедления вращения (cubic-bezier(0.12, 0.72, 0.06, 1)), поэтому
  // интервалы между отскоками естественно растут к концу кручения.
  useEffect(() => {
    if (!spinning) return undefined;
    const el = pointerRef.current;
    if (!el) return undefined;

    const n = Math.max(segments.length, 1);
    const segAngle = 360 / n;
    const turns = 7; // ~7 оборотов за SPIN_MS (в пределах разброса computeStopAngle)
    const totalDeg = turns * 360;

    // easing CSS cubic-bezier(x1,y1,x2,y2): по t находим прогресс p
    const ease = (() => {
      const [x1, y1, x2, y2] = [0.12, 0.72, 0.06, 1];
      const bez = (a, b, t) => 3 * a * t * (1 - t) ** 2 + 3 * b * t ** 2 * (1 - t) + t ** 3;
      return (t) => {
        let lo = 0, hi = 1, mid = t;
        for (let i = 0; i < 24; i++) {
          mid = (lo + hi) / 2;
          if (bez(x1, x2, mid) < t) lo = mid; else hi = mid;
        }
        return bez(y1, y2, mid);
      };
    })();

    const times = [];
    for (let k = 1; k <= n * turns; k++) {
      const target = (k * segAngle) / totalDeg; // доля пути, когда пройден k-й сектор
      if (target >= 0.97) break; // последние «секторы» — уже почти остановка, щелчка нет
      let lo = 0, hi = 1;
      for (let i = 0; i < 20; i++) {
        const m = (lo + hi) / 2;
        if (ease(m) < target) lo = m; else hi = m;
      }
      times.push(((lo + hi) / 2) * SPIN_MS);
    }

    let last = -Infinity;
    const ids = times.map((t) =>
      setTimeout(() => {
        const now = performance.now();
        if (now - last < 45) return; // не наслаивать анимацию друг на друга
        last = now;
        el.classList.remove('wheel-pointer--hit');
        // форсируем reflow, чтобы класс-анимация перезапустилась
        void el.offsetWidth;
        el.classList.add('wheel-pointer--hit');
      }, t)
    );

    return () => ids.forEach(clearTimeout);
  }, [spinning, segments.length]);

  return (
    <div className="wheel-wrap">
      {/* Стационарный корпус с лампочками (не вращается) */}
      <div className="wheel-rim" aria-hidden>
        {Array.from({ length: 24 }).map((_, i) => (
          <span
            key={i}
            className={'bulb' + (spinning ? ' blink' : '')}
            style={{
              transform: `rotate(${i * 15}deg) translateY(-${DECOR_R + 12}px)`,
              animationDelay: `${(i % 4) * 0.1}s`,
            }}
          />
        ))}
      </div>

      {/* Указатель-стрелка справа: подарочный сектор всегда под ней */}
      <div className="wheel-pointer" ref={pointerRef} aria-hidden>
        <svg viewBox="0 0 48 32" className="wheel-pointer-svg">
          <path
            d="M46,16 L14,1 A1,1 0 0 0 12.6,2.2 L24.5,16 L12.6,29.8 A1,1 0 0 0 14,31 Z"
            fill="url(#ptrGrad)"
            stroke="#8a6410"
            strokeWidth="1.4"
          />
          <defs>
            <linearGradient id="ptrGrad" x1="0" y1="0" x2="1" y2="0">
              <stop offset="0%" stopColor="#fff3c4" />
              <stop offset="55%" stopColor="#f5c542" />
              <stop offset="100%" stopColor="#d9a520" />
            </linearGradient>
          </defs>
        </svg>
      </div>

      <svg
        viewBox={`0 0 ${SIZE} ${SIZE}`}
        className="wheel-svg"
        style={{
          transform: `rotate(${rotation}deg)`,
          transition: spinning ? `transform ${SPIN_MS}ms cubic-bezier(0.12, 0.72, 0.06, 1)` : 'none',
        }}
        onTransitionEnd={(e) => {
          if (e.propertyName === 'transform') finish();
        }}
      >
        <defs>
          <radialGradient id="segDark" cx="50%" cy="50%" r="100%">
            <stop offset="0%" stopColor="#3a2f7d" />
            <stop offset="100%" stopColor="#221a4d" />
          </radialGradient>
          <radialGradient id="segGold" cx="50%" cy="50%" r="100%">
            <stop offset="0%" stopColor="#ffd977" />
            <stop offset="100%" stopColor="#e0a92c" />
          </radialGradient>
          <radialGradient id="hubGrad" cx="50%" cy="38%" r="75%">
            <stop offset="0%" stopColor="#2a2f5c" />
            <stop offset="100%" stopColor="#101226" />
          </radialGradient>
          <filter id="labelShadow" x="-40%" y="-40%" width="180%" height="180%">
            <feDropShadow dx="0" dy="1.5" stdDeviation="1.5" floodColor="#000" floodOpacity="0.55" />
          </filter>
        </defs>

        {/* Внешний золотой ободок игровой зоны */}
        <circle cx={CX} cy={CY} r={R + 7} fill="none" stroke="#f5c542" strokeWidth="6" />
        <circle cx={CX} cy={CY} r={R + 2} fill="none" stroke="rgba(0,0,0,.35)" strokeWidth="2" />

        {paths.map(({ d, seg, i }) => {
          const fill = FALLBACK_COLORS[i % 2];
          return <path key={seg.id ?? i} d={d} fill={fill} stroke="#12142b" strokeWidth="2" />;
        })}

        {/* Тексты вдоль сегментов (от центра к краю): строки идут одна за
            другой по радиусу, каждая повёрнута на 90° — читается «лёжа»
            вдоль сектора, как на настоящем колесе фортуны */}
        {paths.map(({ seg, midDeg, i }) => {
          const isGold = i % 2 === 1;
          const words = wrapName(seg.name);
          const fs = fontSizeFor(words, n);
          const lineH = fs * 1.18;
          const fillText = isGold ? '#241a02' : '#fffbe9';
          const startR = R * 0.22; // первая строка ближе к центру
          return (
            <g key={'t' + (seg.id ?? i)} transform={`rotate(${midDeg - 90} ${CX} ${CY})`} filter="url(#labelShadow)">
              {words.map((w, j) => (
                <text
                  key={j}
                  x={CX}
                  y={CY}
                  transform={`translate(${startR + j * lineH}, 0)`}
                  textAnchor="middle"
                  dominantBaseline="central"
                  className="wheel-label"
                  fill={fillText}
                  fontSize={fs}
                >
                  {w}
                </text>
              ))}
            </g>
          );
        })}

        {/* Центральная ступица с логотипом */}
        <circle cx={CX} cy={CY} r="56" fill="url(#hubGrad)" stroke="#f5c542" strokeWidth="4" />
        <circle cx={CX} cy={CY} r="48" fill="none" stroke="rgba(245,197,66,.35)" strokeWidth="1.5" />
        <text x={CX} y={CY - 4} textAnchor="middle" className="wheel-logo">KRZMI</text>
        <text x={CX} y={CY + 18} textAnchor="middle" className="wheel-logo-sub">мерч завода</text>
      </svg>
    </div>
  );
}

/* ---------- helpers ---------- */

/** Перенос названия приза на 1–3 строки для размещения внутри сектора */
function wrapName(name = '', max = 14) {
  const words = String(name).split(/\s+/).filter(Boolean);
  const lines = [];
  let cur = '';
  for (const w of words) {
    if (!cur) cur = w;
    else if ((cur + ' ' + w).length <= max) cur += ' ' + w;
    else { lines.push(cur); cur = w; }
  }
  if (cur) lines.push(cur);
  return lines.slice(0, 3);
}

function fontSizeFor(lines, segCount) {
  let fs = segCount <= 8 ? 21 : segCount <= 12 ? 18 : 15;
  const longest = Math.max(...lines.map((l) => l.length), 1);
  if (longest > 12) fs = Math.max(12, Math.floor(fs * 12 / longest));
  return fs;
}

/**
 * Вычисляет итоговый угол поворота, чтобы сегмент segmentIndex остановился
 * под указателем справа (3 часа). Добавляет несколько полных оборотов и
 * небольшой случайный сдвиг внутри сектора (не ближе 12% к границам).
 */
export function computeStopAngle(segmentIndex, segCount, currentRotation) {
  const segAngle = 360 / Math.max(segCount, 1);
  const center = segmentIndex * segAngle + segAngle / 2;
  const jitter = (Math.random() * 0.76 - 0.38) * segAngle; // ±38% сектора
  const targetMod = ((270 - center - jitter) % 360 + 360) % 360;
  const turns = 6 + Math.floor(Math.random() * 3); // 6–8 оборотов
  const base = Math.ceil(currentRotation / 360) * 360;
  return base + turns * 360 + targetMod;
}
