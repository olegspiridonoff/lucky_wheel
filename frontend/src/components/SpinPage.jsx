import { useCallback, useEffect, useRef, useState } from 'react';
import Wheel, { computeStopAngle } from './Wheel.jsx';
import WinOverlay from './WinOverlay.jsx';
import { api } from '../api/client.js';

/**
 * Страница колеса для клиента. Токен берётся из hash-роутера: /#/spin/<token>
 */
export default function SpinPage({ token }) {
  const [segments, setSegments] = useState([]);
  const [status, setStatus] = useState(null); // null=загрузка
  const [rotation, setRotation] = useState(0); // целевой угол; Wheel финиширует ровно на нём
  const [spinning, setSpinning] = useState(false);
  const [win, setWin] = useState(null);        // {name,color,segment_index}
  const [showOverlay, setShowOverlay] = useState(false);
  const [error, setError] = useState('');
  const plannedPrizeId = useRef(null); // prize_id, выданный сервером (для сверки)
  const serverWinRef = useRef(null);   // объект win из ответа spin API (актуальные поля)
  const segmentsRef = useRef([]);      // актуальный список сегментов для колбэков
  segmentsRef.current = segments;

  useEffect(() => {
    let alive = true;
    (async () => {
      try {
        const [seg, st] = await Promise.all([api.getSegments(), api.getStatus(token)]);
        if (!alive) return;
        setSegments(seg.segments || []);
        setStatus(st);
        // Если токен уже использован — сразу показываем результат без анимации
        if (st.used && st.win) {
          const idx = findIndex(st.win.prize_id, seg.segments);
          setWin({
            id: st.win.prize_id,
            name: st.win.prize_name || st.win.name,
            color: st.win.color,
            image_path: st.win.image_path ?? null,
            description: seg.segments?.[idx]?.description ?? st.win.description ?? null,
            segment_index: idx,
          });
          // Мгновенная установка угла на визуальный сектор под стрелкой
          setRotation(snapAngle(idx, seg.segments.length));
          setShowOverlay(true);
        }
      } catch (e) {
        if (alive) setError(e.message);
      }
    })();
    return () => { alive = false; };
  }, [token]);

  // Колбэк вызывается КОМПОНЕНТОМ КОЛЕСА после полной остановки с индексом
  // сегмента, реально оказавшегося под стрелкой. Приз берётся ПО ЭТОМУ
  // ВИЗУАЛЬНОМУ ИНДЕКСУ из отрисованного списка segments — поэтому надпись
  // в оверлее всегда соответствует сектору под стрелкой (как в эталоне:
  // результат считается из фактического угла после последнего кадра).
  const onSpinEnd = useCallback((visualIdx) => {
    setSpinning((was) => {
      if (!was) return was; // уже обработано
      const idx = Number.isInteger(visualIdx) ? visualIdx : 0;
      const seg = segmentsRef.current[idx];
      const planned = plannedPrizeId.current; // id, который «выдал» сервер
      const serverWin = serverWinRef.current; // ответ spin API (может быть шире списка сегментов)
      let winObj = null;
      if (seg) {
        winObj = {
          id: seg.id,
          name: seg.name,
          color: seg.color,
          image_path: seg.image_path ?? null,
          // Описание берём из СЕРВЕРНОГО ответа, если он есть для этого приза:
          // список /api/public.php?action=segments отдаётся кэшем браузера/IIS и
          // может быть устаревшим (без свежего description). Серверный ответ на
          // spin всегда актуален.
          description:
            (serverWin && Number(serverWin.prize_id) === Number(seg.id) && serverWin.description)
              || seg.description
              || null,
          segment_index: idx,
        };
      } else if (serverWin) {
        // Страховка: визуальный сегмент не найден — показываем серверный приз
        winObj = {
          id: serverWin.prize_id,
          name: serverWin.name || serverWin.prize_name,
          color: serverWin.color,
          image_path: serverWin.image_path ?? null,
          description: serverWin.description ?? null,
          segment_index: idx,
        };
      }
      // Если визуальный сегмент почему-то не совпал с тем, что зафиксировал
      // сервер (например, списание остатков и порядок выдачи разошлись),
      // всё равно показываем СЕРВЕРНЫЙ приз, но колесо стоит на визуальном —
      // такое возможно только при рассинхроне списков; логируем в консоль.
      if (planned != null && seg && Number(planned) !== Number(seg.id)) {
        console.warn('[wheel] визуальный сектор не совпал с серверным призом',
          { visual: seg, serverPrizeId: planned });
      }
      if (winObj) {
        setWin(winObj);
        setTimeout(() => setShowOverlay(true), 350);
      }
      return false;
    });
  }, []);

  const spin = async () => {
    if (spinning) return;
    setError('');
    setSpinning(true);
    try {
      const res = await api.spin(token);
      const w = res.win;
      plannedPrizeId.current = w?.prize_id ?? null;
      serverWinRef.current = w ?? null; // описание/картинка из актуального ответа сервера
      // Индекс целевого приза среди РЕАЛЬНО ОТРИСОВАННЫХ сегментов
      const idx = findIndex(w.prize_id, segmentsRef.current);
      // Дождаться следующего кадра, чтобы анимация стартовала корректно
      requestAnimationFrame(() => {
        // Колесо ОСТАНОВИТСЯ ровно на этом угле (rAF-анимация в Wheel),
        // формула гарантирует — под стрелкой окажется именно idx-й сектор.
        setRotation((cur) => computeStopAngle(idx, segmentsRef.current.length, cur));
      });
      setStatus((s) => ({ ...s, used: true }));
    } catch (e) {
      setSpinning(false);
      plannedPrizeId.current = null;
      setError(e.message || 'Не удалось крутить колесо');
    }
  };

  /* ---------- состояния страницы ---------- */
  if (!status && !error) return <Screen title="Загружаем колесо…" spinner />;

  if (error && !status) {
    return <Screen title="Ошибка" emoji="⚠️">{error}</Screen>;
  }

  if (status && status.valid === false) {
    const text =
      status.reason === 'expired'
        ? 'Срок действия вашей ссылки истёк.'
        : 'Ссылка недействительна. Проверьте адрес или обратитесь к менеджеру.';
    return <Screen title="Увы…" emoji="🔒">{text}</Screen>;
  }

  const alreadyUsed = status?.used && !spinning;

  return (
    <div className="page">
      <header className="hero">
        <div className="brand">KRZMI<span>®</span></div>
        <h1>Колесо фортуны</h1>
        {status?.client?.name && (
          <p className="hello">
            Здравствуйте, <b>{status.client.name}</b>
            {status.client.order_no ? <> · заказ №{status.client.order_no}</> : null}!
          </p>
        )}
        {!alreadyUsed && <p className="hint">Один крут — один приз. Испытайте удачу!</p>}
      </header>

      <Wheel
        segments={segments}
        rotation={rotation}
        spinning={spinning}
        onSpinEnd={onSpinEnd}
      />

      <div className="controls">
        {alreadyUsed ? (
          <button className="btn btn-gold" disabled>Вы уже выиграли 🎁</button>
        ) : (
          <button className="btn btn-gold pulse" onClick={spin} disabled={spinning || !segments.length}>
            {spinning ? 'Крутится…' : '🎰 Испытай удачу'}
          </button>
        )}
        {error && <p className="inline-error">{error}</p>}
      </div>

      {showOverlay && win && (
        <WinOverlay prize={win} onClose={() => setShowOverlay(false)} />
      )}
    </div>
  );
}

/* ---------- helpers ---------- */
function findIndex(prizeId, segs = []) {
  const i = segs.findIndex((s) => s.id === Number(prizeId));
  return i >= 0 ? i : 0;
}

/** Мгновенная установка угла на сегмент (без анимации) для повторного визита.
 *  Указатель справа; сектор i имеет центр на i*seg (по часовой от 3ч),
 *  CSS rotate(R) — тоже по часовой: под стрелкой R = -центр сектора. */
function snapAngle(index, count) {
  const segAngle = 360 / Math.max(count, 1);
  return -index * segAngle;
}

function Screen({ title, emoji, children, spinner }) {
  return (
    <div className="page center-page">
      <div className="brand">KRZMI<span>®</span></div>
      <h1 style={{ marginTop: 8 }}>{title}</h1>
      {emoji && <div className="big-emoji">{emoji}</div>}
      {spinner && <div className="spinner" />}
      {children && <p className="hint">{children}</p>}
    </div>
  );
}
