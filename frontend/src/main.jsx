import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import SpinPage from './components/SpinPage.jsx';
import { mockMode } from './api/client.js';
import { mockTestTokens, mockCreateToken, resetMockDb } from './api/mock.js';
import './styles/app.css';

/**
 * Баннер режима тестирования (без бэкенда): быстрые ссылки на заранее
 * подготовленные токены, генерация нового токена и сброс "БД" в localStorage.
 */
function MockBanner() {
  const [tokens, setTokens] = useState(mockTestTokens);

  if (!mockMode) return null;

  const labels = ['клиент №1', 'клиент №2', 'клиент №3', 'просрочен', 'уже выигран'];

  return (
    <div className="mock-banner">
      <b>🧪 Режим теста — бэкенд не требуется</b>
      <span className="mock-links">
        {tokens.map((t, i) => (
          <a key={t} href={`#/spin/${t}`}>
            {labels[i] || 'новый'}
          </a>
        ))}
        <a
          href="#"
          onClick={(e) => {
            e.preventDefault();
            const t = mockCreateToken();
            setTokens((prev) => [...prev, t]);
            window.location.hash = `#/spin/${t}`;
          }}
        >
          + новый токен
        </a>
        <a
          href="#"
          className="mock-reset"
          onClick={(e) => {
            e.preventDefault();
            resetMockDb();
            setTokens(mockTestTokens);
            window.location.hash = `#/spin/${mockTestTokens[0]}`;
            window.location.reload();
          }}
        >
          ↺ сброс
        </a>
      </span>
    </div>
  );
}

/**
 * Простейший hash-роутер:
 *   /#/spin/<token>  -> страница колеса
 *   иначе            -> приглашение получить ссылку
 */
function App() {
  const [route, setRoute] = useState(window.location.hash);

  useEffect(() => {
    const onHash = () => setRoute(window.location.hash);
    window.addEventListener('hashchange', onHash);
    return () => window.removeEventListener('hashchange', onHash);
  }, []);

  const m = route.match(/^#\/spin\/([a-f0-9]{32})$/i);

  return (
    <>
      <MockBanner />
      {m ? (
        <SpinPage token={m[1]} />
      ) : (
        <div className="page center-page">
          <div className="brand">KRZMI<span>®</span></div>
          <h1>Колесо фортуны</h1>
          <div className="big-emoji">🎡</div>
          <p className="hint">
            Индивидуальная ссылка на игру приходит в подарок к вашему заказу.
            <br />
            Проверьте SMS или e-mail от менеджера KRZMI.
          </p>
          {mockMode && (
            <p className="hint">
              Или откройте одну из тестовых ссылок в баннере сверху ⬆️
            </p>
          )}
        </div>
      )}
    </>
  );
}

createRoot(document.getElementById('root')).render(<App />);
