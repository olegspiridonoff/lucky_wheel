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
const HUB_R = 56;         // радиус центральной ступицы с логотипом (текст не должен его касаться)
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

  // Сегмент i занимает сектор [i*segAngle, (i+1)*segAngle] в углах SVG
  // (cos/sin при y-оси вниз дают отсчёт ПО часовой от направления на 3 часа).
  // Указатель стоит справа (0°), поэтому в покое под ним — сектор i=0.
  // ВАЖНО: индексы считаются по тому же списку segments, который рисует колесо,
  // а не по «сырому» ответу API — иначе порядок сегментов может разойтись.
  const paths = useMemo(() => {
    return segments.map((s, i) => {
      const a0 = (i * segAngle * Math.PI) / 180;
      const a1 = ((i + 1) * segAngle * Math.PI) / 180;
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
    const turns = 8; // верхняя граница разброса computeStopAngle (6–8 об + <1 сектора)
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

      {/* Указатель-стрелка справа, остриём к колесу (влево) */}
      <div className="wheel-pointer" ref={pointerRef} aria-hidden>
        <svg viewBox="-4 -4 56 40" className="wheel-pointer-svg">
          <defs>
            <linearGradient id="ptrGrad" x1="0" y1="0" x2="1" y2="0">
              <stop offset="0%" stopColor="#fff3c4" />
              <stop offset="55%" stopColor="#f5c542" />
              <stop offset="100%" stopColor="#d9a520" />
            </linearGradient>
          </defs>
          {/* Форма рисуется симметричной относительно горизонтали, поэтому
              отскок = translateX без искажений. Остриё слева (x≈2), хвост справа. */}
          <path
            d="M2,16 L26,3 Q28,1.5 30,3 L46,3 Q50,3 50,7 L50,25 Q50,29 46,29 L30,29 Q28,30.5 26,29 Z"
            fill="url(#ptrGrad)"
            stroke="#8a6410"
            strokeWidth="1.6"
            strokeLinejoin="round"
          />
        </svg>
      </div>

      <svg
        viewBox={`0 0 ${SIZE} ${SIZE}`}
        className="wheel-svg"
        style={{
          transform: `rotate(${rotation}deg)`,
          // Направление вращения берём из знака целевого угла (data-dir на указателе):
          // колесо крутится ПРОТИВ часовой, сектор под стрелкой и есть выигрышный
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

        {/* Тексты вдоль сегментов (от центра к краю), выровнены по левому краю
            (как на реальном колесе фортуны). Ключевой момент против «каши»:
            каждая СТРОКА — отдельный поворот <g rotate(90-midDeg)> со своим
            радиальным смещением translate(r,0). Строки занимают НЕПЕРЕСЕКАЮЩИЕСЯ
            радиальные полосы [r_i, r_{i+1}], поэтому физически не могут наехать
            друг на друга даже при переполнении ширины сектора.
            Размещение — ОТ ЦЕНТРА: блок начинается сразу за ступицей и растёт
            к ободу (не сдвигается наружу, как делалось раньше). Если длинному
            названию не хватает места, шрифт уменьшается, чтобы весь блок
            гарантированно остался внутри сектора. */}
        {paths.map(({ seg, midDeg, i }) => {
          const isGold = i % 2 === 1;
          const lines = wrapName(seg.name);
          const fillText = isGold ? '#241a02' : '#fffbe9';
          const rot = `rotate(${90 - midDeg} ${CX} ${CY})`;
          // Коридор текста: от края ступицы (+8) до внутреннего обода (-10)
          const zoneStart = HUB_R + 8;   // 64
          const zoneEnd = R - 10;        // 224
          let fs = fontSizeFor(lines, n);
          let lineH = fs * 1.3;
          // Стартуем от центра; при переполнении уменьшаем шрифт, а не уезжаем к ободу
          while (lines.length * lineH > zoneEnd - zoneStart && fs > 9) {
            fs -= 1;
            lineH = fs * 1.3;
          }
          const startR = zoneStart;
          return (
            <g key={'t' + (seg.id ?? i)} filter="url(#labelShadow)">
              {lines.map((w, j) => (
                <g key={j} transform={rot}>
                  <text
                    x={CX}
                    y={CY}
                    transform={`translate(${startR + j * lineH}, 0)`}
                    textAnchor="start"
                    dominantBaseline="central"
                    className="wheel-label"
                    fill={fillText}
                    fontSize={fs}
                  >
                    {w}
                  </text>
                </g>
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
 * точно под указателем СПРАВА (3 часа).
 *
 * Математика (важно для соответствия «выигрыш = сектор под стрелкой»):
 *  - в SVG-координатах (y вниз) cos/sin дают углы ПО ЧАСОВОЙ от направления
 *    на 3 часа: сегмент i занимает дугу [i*segAngle, (i+1)*segAngle];
 *  - CSS transform rotate(R) — тот же смысл (положительный = по часовой),
 *    поэтому итоговая позиция центра: center + R ≡ 0 (mod 360);
 *  - вращение идёт ПРОТИВ часовой (rotation уменьшается): именно этот сектор
 *    на глазах проходит под стрелку, и он же объявляется победителем.
 * Добавляет целые обороты РОВНО так, чтобы итог гарантированно был меньше
 * текущего угла (строго против часовой, без рывка назад при малом остатке).
 */
export function computeStopAngle(segmentIndex, segCount, currentRotation) {
  const segAngle = 360 / Math.max(segCount, 1);
  const idx = ((Math.round(segmentIndex) % segCount) + segCount) % segCount; // защита от некорректного индекса
  const center = idx * segAngle + segAngle / 2;
  const jitter = (Math.random() * 0.5 - 0.25) * segAngle; // ±25% сектора — всегда внутри сектора
  const targetMod = ((((-center - jitter) % 360) + 360) % 360); // нужная фаза rotation
  const curMod = ((currentRotation % 360) + 360) % 360;
  // сколько градусов проехать против часовой до целевой фазы (0 < ccw <= 360)
  const ccw = (((curMod - targetMod) % 360) + 360) % 360 || 360;
  const turns = 6 + Math.floor(Math.random() * 3); // 6–8 полных оборотов
  return currentRotation - (turns * 360 + ccw);
}
