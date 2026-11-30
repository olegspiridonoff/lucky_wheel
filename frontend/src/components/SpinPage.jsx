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
  const pendingWin = useRef(null);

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
            segment_index: idx,
          });
          setRotation(snapAngle(idx, seg.segments.length));
          setShowOverlay(true);
        }
      } catch (e) {
        if (alive) setError(e.message);
      }
    })();
    return () => { alive = false; };
  }, [token]);

  const onSpinEnd = useCallback(() => {
    setSpinning((was) => {
      if (!was) return was; // уже обработано
      if (pendingWin.current) {
        setWin(pendingWin.current);
        setTimeout(() => setShowOverlay(true), 350);
        pendingWin.current = null;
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
      // Индекс берём НЕ из segment_index ответа API, а вычисляем по prize_id
      // среди реально отрисованных сегментов — иначе малейшее расхождение
      // порядка/состава спискаSegments и данных бэкенда даёт «выигрыш не тот,
      // что под стрелкой» (напр. колесо встало на Рюкзак, а призван Худи).
      const idx = findIndex(w.prize_id, segments);
      pendingWin.current = { ...w, segment_index: idx };
      // Дождаться следующего кадра, чтобы анимация стартовала корректно
      requestAnimationFrame(() => {
        // Единый источник истины: колесо ОСТАНОВИТСЯ ровно на этом угле
        // (rAF-анимация в Wheel), а формула гарантирует — под стрелкой
        // окажется именно idx-й сектор. Значит выигрыш = то, что видно.
        setRotation((cur) => computeStopAngle(idx, segments.length, cur));
      });
      setStatus((s) => ({ ...s, used: true }));
    } catch (e) {
      setSpinning(false);
      pendingWin.current = null;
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

  const alreadyUsed = status?.used && !spinning && !pendingWin.current;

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
 *  Указатель справа; в SVG сектор i занимает дугу [i*seg, (i+1)*seg] по часовой
 *  от 3ч, CSS rotate(R) — тоже по часовой: под стрелкой R = -(центр сектора). */
function snapAngle(index, count) {
  const segAngle = 360 / Math.max(count, 1);
  const center = index * segAngle + segAngle / 2;
  return -center;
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
