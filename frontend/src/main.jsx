import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import SpinPage from './components/SpinPage.jsx';
import './styles/app.css';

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
  if (m) return <SpinPage token={m[1]} />;

  return (
    <div className="page center-page">
      <div className="brand">KRZMI<span>®</span></div>
      <h1>Колесо фортуны</h1>
      <div className="big-emoji">🎡</div>
      <p className="hint">
        Индивидуальная ссылка на игру приходит в подарок к вашему заказу.
        <br />
        Проверьте SMS или e-mail от менеджера KRZMI.
      </p>
    </div>
  );
}

createRoot(document.getElementById('root')).render(<App />);
