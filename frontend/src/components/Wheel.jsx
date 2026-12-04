import { useEffect, useMemo, useRef } from 'react';

/**
 * Колесо фортуны (SVG) + rAF-анимация в стиле эталона на чистом HTML.
 * props:
 *  - segments: [{id, name, color}]
 *  - rotation: целевой итоговый угол поворота колеса (градусы). При его
 *    изменении колесо плавно крутится и ОСТАНАВЛИВАЕТСЯ ровно на этом угле.
 *  - spinning: идёт ли кручение (для мигания лампочек)
 *  - onSpinEnd(winIndex): вызывается ПОСЛЕ полной остановки с индексом
 *    сегмента, реально оказавшегося ПОД СТРЕЛКОЙ (выигрыш считывается с
 *    визуальной позиции — единый источник истины, рассогласование невозможно).
 *
 * ГЕОМЕТРИЯ (как в эталоне «стрелка справа»):
 *  - сектор i занимает дугу [i*seg - seg/2, (i+1)*seg - seg/2] в CSS-углах
 *    (по часовой от направления на 3 часа); сектор 0 по умолчанию смотрит
 *    строго вправо — на стрелку;
 *  - указатель стоит СПРАВА (угол 0°), колесо вращается ПО ЧАСОВОЙ;
 *  - при угле вращения R под стрелкой находится сектор
 *    floor(((360 - R mod 360) + seg/2) mod 360 / seg)   — та же формула,
 *    что в эталонном HTML.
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
  const startedRef = useRef(false); // была ли уже запущена хотя бы одна анимация
  const onSpinEndRef = useRef(onSpinEnd);
  onSpinEndRef.current = onSpinEnd;
  const pointerAngleRef = useRef(0); // отклонение стрелки, градусы (пружина)
  const tickFnRef = useRef(null);    // функция звука щелчка

  // Сектор i: центр на i*seg (по часовой от 3ч) => сектор 0 смотрит на стрелку
  const paths = useMemo(() => {
    return segments.map((s, i) => {
      const a0 = ((i * segAngle - segAngle / 2) * Math.PI) / 180;
      const a1 = (((i + 1) * segAngle - segAngle / 2) * Math.PI) / 180;
      const x0 = CX + R * Math.cos(a0), y0 = CY + R * Math.sin(a0);
      const x1 = CX + R * Math.cos(a1), y1 = CY + R * Math.sin(a1);
      const large = segAngle > 180 ? 1 : 0;
      return {
        d: `M${CX},${CY} L${x0.toFixed(2)},${y0.toFixed(2)} A${R},${R} 0 ${large} 1 ${x1.toFixed(2)},${y1.toFixed(2)} Z`,
        midDeg: i * segAngle,               // направление центра сектора
        edgeDeg: i * segAngle - segAngle / 2, // граница (там штырёк)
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

  // Анимация вращения (rAF, easeOutQuart, ПО ЧАСОВОЙ — как в эталоне).
  // Каждый кадр проверяем, прошла ли очередная ГРАНИЦА сектора под остриём:
  // если да — стрелка резко отклоняется («цепляется» за край, как собачка
  // храповика) и упруго возвращается пружиной (×0.78 каждый кадр) + щелчок.
  // ПОБЕДИТЕЛЬ ОПРЕДЕЛЯЕТСЯ ПОСЛЕ ФИНАЛЬНОГО КАДРА из фактического угла —
  // выигрыш всегда равен тому, что визуально стоит под стрелкой.
  useEffect(() => {
    const svg = svgRef.current;
    if (!svg) return undefined;
    const targetAngle = Number(rotation);
    if (!Number.isFinite(targetAngle)) return undefined;
    // Первый рендер: просто фиксируем начальный угол без анимации.
    // Дальнейшие изменения rotation всегда анимируем (даже если угол случайно
    // совпал с текущим — повторный спин должен проигрываться).
    if (!startedRef.current) {
      startedRef.current = true;
      if (targetAngle === rotationRef.current) return undefined;
    }

    const startDeg = rotationRef.current;
    const total = targetAngle - startDeg; // > 0 => по часовой
    const duration = Math.abs(total) >= 90 ? SPIN_MS : 700;
    const startTime = performance.now();

    // Индекс границы, ближайшей к текущему углу (границы — на кратных segAngle)
    let lastTick = Math.round(startDeg / segAngle);

    const animate = (now) => {
      const progress = Math.min((now - startTime) / duration, 1);
      const eased = 1 - Math.pow(1 - progress, 4); // easeOutQuart
      const cur = startDeg + total * eased;
      rotationRef.current = cur;
      svg.style.transform = `rotate(${cur}deg)`;

      // Пересечена ли граница сектора?
      const tickIdx = Math.round(cur / segAngle);
      if (tickIdx !== lastTick) {
        lastTick = tickIdx;
        if (progress < 1) {
          // Ось покачивания — у ОСНОВАНИЯ стрелки (правый край, см. app.css),
          // поэтому отклоняется именно КОНЧИК (левый край). Колесо идёт по
          // часовой — правый край движется ВНИЗ, штырёк границы цепляет кончик
          // и гонит его ПО ХОДУ движения колеса, т.е. тоже вниз. В CSS-углах
          // (y вниз) положительный rotate поднимает левый край, поэтому
          // отклонение кончика вниз = rotate(-24°).
          pointerAngleRef.current = -24;
          tickFnRef.current?.();
        }
      }

      // Пружинный возврат стрелки
      pointerAngleRef.current *= 0.78;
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
        // Выигрыш СЧИТЫВАЕТСЯ С ВИЗИУАЛЬНОЙ ПОЗИЦИИ под стрелкой справа
        const winIdx = segmentUnderPointer(targetAngle, n);
        onSpinEndRef.current?.(winIdx);
      }
    };

    rafRef.current = requestAnimationFrame(animate);
    return () => cancelAnimationFrame(rafRef.current);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rotation, segAngle, n]);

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
          у ОСНОВАНИЯ (правый край, как в эталонном HTML), поэтому при проходе
          границы сектора отклоняется именно КОНЧИК стрелки («цепляется» за
          штырьки на границах секторов) и упруго возвращается пружиной. */}
      <div className="wheel-pointer" ref={pointerElRef} aria-hidden>
        <svg viewBox="-6 -6 68 52" className="wheel-pointer-svg">
          <defs>
            <linearGradient id="ptrGrad" x1="0" y1="0" x2="1" y2="0">
              <stop offset="0%" stopColor="#fff3c4" />
              <stop offset="55%" stopColor="#f5c542" />
              <stop offset="100%" stopColor="#d9a520" />
            </linearGradient>
          </defs>
          {/* Треугольник-язычок: кончик слева (смотрит на центр колеса),
              скруглённое основание справа (там же ось покачивания) */}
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
        /* transform-origin по центру + transform-box: view-box — надёжный центр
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
          // Цвет сектора = цвет приза из админки (вкладка «Призы»).
          // Если у приза цвета нет — шахматная запасная палитра.
          const c = (seg.color || '').trim();
          const fill = /^#[0-9a-fA-F]{3,8}$/.test(c) ? c : FALLBACK_COLORS[i % 2];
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
          // Текст: на тёмных секторах — светлый, на светлых — тёмный.
          // Тональность считаем из цвета приза (YIQ), если задан.
          const isGold = i % 2 === 1;
          let lightText = !isGold;
          const c = (seg.color || '').trim();
          if (/^#[0-9a-fA-F]{6}$/.test(c)) {
            const r = parseInt(c.slice(1, 3), 16), g = parseInt(c.slice(3, 5), 16), b = parseInt(c.slice(5, 7), 16);
            const yiq = (r * 299 + g * 587 + b * 114) / 1000;
            lightText = yiq < 150; // тёмный цвет -> белый текст
          }
          const lines = wrapName(seg.name);
          const fillText = lightText ? '#fffbe9' : '#241a02';
          const rot = `rotate(${midDeg} ${CX} ${CY})`;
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
 * Индекс сегмента, находящегося ПОД СТРЕЛКОЙ СПРАВА (0°) при угле вращения R.
 * Формула идентична эталонному HTML:
 *   normalized = ((R % 360) + 360) % 360
 *   winIndex   = floor(((360 - normalized + seg/2) % 360) / seg)
 */
export function segmentUnderPointer(rotationDeg, segCount) {
  const seg = 360 / Math.max(segCount, 1);
  const norm = ((rotationDeg % 360) + 360) % 360;
  const idx = Math.floor((((360 - norm + seg / 2) % 360) + 360) % 360 / seg);
  return Math.min(Math.max(idx, 0), segCount - 1);
}

/**
 * Целевой абсолютный угол поворота, при котором сегмент segmentIndex
 * останавливается под указателем справа (3 часа). Вращение ПО ЧАСОВОЙ
 * (угол растёт) на 6–8 оборотов + остаток, со случайным смещением
 * ±25% ширины сектора (оставается строго внутри нужного сектора).
 *
 * Совместимость с segmentUnderPointer гарантирована той же геометрией:
 * центр сектора i после rotate(R) оказывается на i*seg + R; нужно ≡ 0 (mod 360).
 */
export function computeStopAngle(segmentIndex, segCount, currentRotation) {
  const segAngle = 360 / Math.max(segCount, 1);
  const idx = ((Math.round(segmentIndex) % segCount) + segCount) % segCount;
  const curMod = ((currentRotation % 360) + 360) % 360;
  const base = (((-idx * segAngle) % 360) + 360) % 360; // фаза «центр idx на стрелке»
  const jitter = (Math.random() * 0.5 - 0.25) * segAngle; // ±25% ширины сектора
  const targetMod = (((base + jitter) % 360) + 360) % 360;
  const cw = (((targetMod - curMod) % 360) + 360) % 360 || 360; // путь по часовой
  const turns = 6 + Math.floor(Math.random() * 3);
  return currentRotation + (turns * 360 + cw);
}
