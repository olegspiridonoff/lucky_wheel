import { useEffect, useMemo, useRef } from 'react';

/**
 * Колесо фортуны (SVG) + rAF-анимация в стиле эталона на чистом HTML.
 * props:
 *  - segments: [{id, name, color}]
 *  - rotation: целевой итоговый угол поворота колеса (градусы). При его
 *    изменении колесо плавно крутится против часовой и ОСТАНАВЛИВАЕТСЯ ровно
 *    на этом угле — что под стрелкой справа в момент остановки, то и выиграло
 *    (выигрыш считывается с визуальной позиции, единый источник истины).
 *  - spinning: идёт ли кручение (для мигания лампочек)
 *  - onSpinEnd: колбэк по факту полной остановки
 */

const SIZE = 560;
const CX = SIZE / 2;
const CY = SIZE / 2;
const R = 234;            // радиус игровой зоны сегментов
const HUB_R = 56;         // радиус центральной ступицы с логотипом
const DECOR_R = 258;      // радиус декоративного обода с лампочками
const SPIN_MS = 5200;

// Палитра «шахматных» секторов: тёмно-фиолетовый / золотой
const DARK_FILL = 'url(#segDark)';
const GOLD_FILL = 'url(#segGold)';
const FALLBACK_COLORS = [DARK_FILL, GOLD_FILL];

export default function Wheel({ segments = [], rotation = 0, spinning = false, onSpinEnd }) {
  const n = Math.max(segments.length, 1);
  const segAngle = 360 / n;

  const svgRef = useRef(null);
  const pointerElRef = useRef(null);
  const rotationRef = useRef(0);   // реально отрисованный угол (источник истины)
  const rafRef = useRef(0);
  const endedRef = useRef(true);   // текущая анимация завершена (для onSpinEnd)
  const onSpinEndRef = useRef(onSpinEnd);
  onSpinEndRef.current = onSpinEnd;
  const pointerAngleRef = useRef(0); // отклонение стрелки, градусы (пружина)
  const lastTickRef = useRef(null);  // индекс границы сектора последнего щелчка
  const tickFnRef = useRef(null);    // функция звука щелчка

  // Сегмент i занимает сектор [i*segAngle, (i+1)*segAngle] в углах SVG
  // (cos/sin при y-оси вниз дают отсчёт ПО часовой от направления на 3 часа).
  // Указатель стоит справа (0°), поэтому в покое под ним — сектор i=0.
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
        edgeDeg: i * segAngle, // граница сектора (там штырёк-«пимпочка»)
        seg: s,
        i,
      };
    });
  }, [segments, segAngle]);

  // Короткий синтетический щелчок (без внешних аудиофайлов), как в эталоне
  useEffect(() => {
    let audioCtx = null;
    tickFnRef.current = () => {
      try {
        const AC = window.AudioContext || window.webkitAudioContext;
        if (!AC) return;
        if (!audioCtx) audioCtx = new AC();
        if (audioCtx.state === 'suspended') audioCtx.resume();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.type = 'triangle';
        osc.frequency.setValueAtTime(520, audioCtx.currentTime);
        osc.frequency.exponentialRampToValueAtTime(110, audioCtx.currentTime + 0.03);
        gain.gain.setValueAtTime(0.12, audioCtx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + 0.03);
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.start();
        osc.stop(audioCtx.currentTime + 0.035);
      } catch { /* звук не критичен */ }
    };
    return () => {
      tickFnRef.current = null;
      try { audioCtx?.close(); } catch { /* ignore */ }
    };
  }, []);

  // Анимация вращения (rAF, easeOutQuart). Каждый кадр проверяем, прошла ли
  // очередная ГРАНИЦА сектора под остриём стрелки: если да — стрелка резко
  // отклоняется («цепляется» за край сегмента, как собачка храповика) и затем
  // упруго возвращается пружиной (×0.8 каждый кадр) + щелчок. Колесо финиширует
  // РОВНО на целевом угле — победитель всегда совпадает с тем, что под стрелкой.
  useEffect(() => {
    const svg = svgRef.current;
    if (!svg) return undefined;
    const targetAngle = Number(rotation);
    if (!Number.isFinite(targetAngle) || targetAngle === rotationRef.current) return undefined;

    const startDeg = rotationRef.current;
    const total = targetAngle - startDeg; // < 0 => против часовой
    const duration = Math.abs(total) >= 90 ? SPIN_MS : 700;
    const startTime = performance.now();
    endedRef.current = false;

    // Индекс границы, ближайшей к текущему углу (первый же проход даёт щелчок)
    let lastTick = Math.round(startDeg / segAngle);
    lastTickRef.current = lastTick;

    const animate = (now) => {
      const progress = Math.min((now - startTime) / duration, 1);
      const eased = 1 - Math.pow(1 - progress, 4); // easeOutQuart
      const cur = startDeg + total * eased;
      rotationRef.current = cur;
      svg.style.transform = `rotate(${cur}deg)`;

      // Пересечена ли граница сектора? (границы — на кратных segAngle;
      // Math.round от текущего угла = индекс ближайшей границы)
      const tickIdx = Math.round(cur / segAngle);
      if (tickIdx !== lastTick) {
        const isFinalStop = progress >= 1; // целевая фаза всегда кратна segAngle
        lastTick = tickIdx;
        lastTickRef.current = tickIdx;
        if (!isFinalStop) {
          // Резкое отклонение НАВСТРЕЧУ ходу (колесо идёт против часовой —
          // остриё уходит вверх, задевая край сегмента) + щелчок.
          // Отклонение НЕ перекрывает сектор под стрелкой: ось — у острия,
          // выигрышный приз остаётся читаемым в момент остановки.
          pointerAngleRef.current = -26;
          tickFnRef.current?.();
        }
      }

      // Пружинный возврат стрелки
      pointerAngleRef.current *= 0.8;
      if (Math.abs(pointerAngleRef.current) < 0.1) pointerAngleRef.current = 0;
      const el = pointerElRef.current;
      if (el) el.style.transform = `translateY(-50%) rotate(${pointerAngleRef.current}deg)`;

      if (progress < 1) {
        rafRef.current = requestAnimationFrame(animate);
      } else {
        // Финиш: угол точно целевой, стрелка в покое
        rotationRef.current = targetAngle;
        svg.style.transform = `rotate(${targetAngle}deg)`;
        pointerAngleRef.current = 0;
        if (el) el.style.transform = 'translateY(-50%) rotate(0deg)';
        endedRef.current = true;
        onSpinEndRef.current?.();
      }
    };

    rafRef.current = requestAnimationFrame(animate);
    return () => cancelAnimationFrame(rafRef.current);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rotation, segAngle]);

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

      {/* Указатель-стрелка СПРАВА, остриём к колесу (влево). Ось покачивания —
          у основания (правый край), поэтому отклонение выглядит как живой
          язычок, цепляющийся за штырьки на границах секторов. */}
      <div className="wheel-pointer" ref={pointerElRef} aria-hidden>
        <svg viewBox="-4 -4 64 48" className="wheel-pointer-svg">
          <defs>
            <linearGradient id="ptrGrad" x1="0" y1="0" x2="1" y2="0">
              <stop offset="0%" stopColor="#fff3c4" />
              <stop offset="55%" stopColor="#f5c542" />
              <stop offset="100%" stopColor="#d9a520" />
            </linearGradient>
          </defs>
          {/* Треугольник-язычок: остриё слева (смотрит на центр колеса),
              скруглённое основание справа (ось вращения) */}
          <path
            d="M0,20 L48,3 Q56,1 56,10 L56,30 Q56,39 48,37 Z"
            fill="url(#ptrGrad)"
            stroke="#8a6410"
            strokeWidth="2"
            strokeLinejoin="round"
          />
        </svg>
      </div>

      <svg
        ref={svgRef}
        viewBox={`0 0 ${SIZE} ${SIZE}`}
        className="wheel-svg"
        /* transform-origin по центру + transform-box: fill-box — надёжный центр
           вращения для SVG-элемента во всех браузерах (иначе rotate может
           крутить вокруг левого верхнего угла и визуально «съезжать») */
        style={{
          transformOrigin: '50% 50%',
          transformBox: 'view-box',
          willChange: 'transform',
          transform: `rotate(${rotationRef.current}deg)`,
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

        {/* Штырьки на границах секторов — с ними стрелка «цепляется» визуально */}
        {paths.map(({ edgeDeg, seg, i }) => (
          <g key={'pin' + (seg.id ?? i)} transform={`rotate(${edgeDeg} ${CX} ${CY})`}>
            <circle cx={CX + R} cy={CY} r="4.5" fill="#fffbe9" stroke="#8a6410" strokeWidth="1.2" />
          </g>
        ))}

        {/* Тексты вдоль секторов (от центра к краю): каждая строка занимает
            фиксированный радиальный слот [start+j*h, start+(j+1)*h] — слоты не
            пересекаются, «каша» невозможна. Блок стартует сразу за ступицей и
            умещается до обода; при нехватке места уменьшается шрифт. */}
        {paths.map(({ seg, midDeg, i }) => {
          const isGold = i % 2 === 1;
          const lines = wrapName(seg.name);
          const fillText = isGold ? '#241a02' : '#fffbe9';
          const rot = `rotate(${90 - midDeg} ${CX} ${CY})`;
          const zoneStart = HUB_R + 8;   // 64 — сразу за кругом логотипа
          const zoneEnd = R - 12;        // 222 — внутренний край игрового обода
          let fs = fontSizeFor(lines, n);
          let lineH = fs * 1.25;
          while (lines.length * lineH > zoneEnd - zoneStart && fs > 9) {
            fs -= 1;
            lineH = fs * 1.25;
          }
          return (
            <g key={'t' + (seg.id ?? i)} filter="url(#labelShadow)">
              {lines.map((w, j) => (
                <g key={j} transform={rot}>
                  <text
                    x={CX}
                    y={CY}
                    transform={`translate(${zoneStart + j * lineH}, 0)`}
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
 * Вычисляет ЦЕЛЕВОЙ абсолютный угол поворота, при котором сегмент
 * segmentIndex останавливается ТОЧНО под указателем справа (3 часа).
 * Анимируется этот угол в rAF (см. компонент), поэтому визуальная позиция и
 * объявленный выигрыш физически не могут разойтись: колесо финиширует ровно
 * на возвращённом угле, а формула гарантирует — под стрелкой будет idx-й сектор.
 *
 * Вывод: центр сектора i в SVG-углах = i*seg + seg/2 (по часовой от 3ч);
 * после CSS rotate(R) он окажется на center + R; нужно center + R ≡ 0 (mod 360).
 * Движение строго против часовой (R уменьшается) на 6–8 оборотов + остаток,
 * со случайным смещением ±25% ширины сектора (всегда внутри сектора).
 */
export function computeStopAngle(segmentIndex, segCount, currentRotation) {
  const segAngle = 360 / Math.max(segCount, 1);
  const idx = ((Math.round(segmentIndex) % segCount) + segCount) % segCount;
  const center = idx * segAngle + segAngle / 2;
  const jitter = (Math.random() * 0.5 - 0.25) * segAngle;
  const targetMod = ((((-center - jitter) % 360) + 360) % 360); // фаза rotation в конце
  const curMod = ((currentRotation % 360) + 360) % 360;
  const ccw = (((curMod - targetMod) % 360) + 360) % 360 || 360; // путь против часовой
  const turns = 6 + Math.floor(Math.random() * 3);
  return currentRotation - (turns * 360 + ccw);
}
