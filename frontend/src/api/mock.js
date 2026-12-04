/**
 * Мок-бэкенд для запуска БЕЗ PHP/MySQL (режим VITE_MOCK=1 или ?mock=1).
 *
 * Полностью повторяет контракт публичного API:
 *   segments / status / spin, одноразовые токены, взвешенный по остатку
 *   выбор приза (stock=0 -> шанс 0%), списание остатка, запись выигрыша.
 *
 * Состояние хранится в localStorage (ключ krzmi_mock_db_v1), поэтому
 * остатки "привоза" переживают перезагрузку страницы. Кнопка сброса —
 * в баннере режима теста (?mock=1&reset=1 или клик по ссылке "сбросить").
 */

// v2: семенные названия призов укорочены — старая база с длинными именами
// и старыми токенами сбрасывается автоматически при загрузке
// v4: в моке появились description/image_path у призов и описание в ответах
// status/spin — старая localStorage-база без этих полей пересоздаётся.
const DB_KEY = 'krzmi_mock_db_v4';

// Порядок = sort_order из sql/schema.sql, чтобы индексы сегментов мока
// совпадали с колесом на боевом бэкенде
const PRIZE_SEED = [
  { name: 'Банный халат',   color: '#E74C3C', stock: 2,  description: 'Тёплый махровый халат — идеально после бани.' },
  { name: 'Полотенце',      color: '#E67E22', stock: 5,  description: 'Большое банное полотенце из плотного хлопка.' },
  { name: 'Термос',         color: '#F1C40F', stock: 5,  description: 'Держит тепло до 12 часов, объём 0,75 л.' },
  { name: 'Рюкзак',         color: '#2ECC71', stock: 3,  description: 'Городской рюкзак с отделением для ноутбука.' },
  { name: 'Термокружка',    color: '#1ABC9C', stock: 8,  description: 'Удобная кружка 400 мл с крышкой-непроливайкой.' },
  { name: 'Безрукавка',     color: '#3498DB', stock: 4,  description: 'Стильная флисовая безрукавка унисекс.' },
  { name: 'Шоппер',         color: '#9B59B6', stock: 6,  description: 'Вместительная сумка-шоппер из плотной ткани.' },
  { name: 'Панно',          color: '#8E44AD', stock: 3,  description: 'Декоративное деревянное панно для интерьера.' },
  { name: 'Шампанское',     color: '#C0392B', stock: 1,  description: 'Ящик игристого (4 бутылки) — только самовывоз, 18+.' },
  { name: 'Бутылочница',    color: '#7F8C8D', stock: 2,  description: 'Настенная бутылочница в форме АК-47 на 6 бутылок.' },
  { name: 'Скидка 10%',     color: '#2980B9', stock: 50, description: 'Промокод на скидку 10% действующий 30 дней.' },
  { name: 'Худи',           color: '#16A085', stock: 4,  description: 'Тёплое худи с капюшоном, размер L/XL.' },
];

const TEST_TOKENS = [
  'a1b2c3d4e5f60718293a4b5c6d7e8f90', // основной тестовый токен
  'deadbeefdeadbeefdeadbeefdeadbeef', // второй клиент
  'cafebabecafebabecafebabecafebabe', // третий клиент
  '000000000000000000000000000000ff', // просроченная ссылка
  'ffffffffffffffffffffffffffffffff', // уже использованная ссылка (выиграна)
];

function hex32() {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');
}

function freshDb() {
  const prizes = PRIZE_SEED.map((p, i) => ({ id: i + 1, ...p, initial_stock: p.stock }));
  const now = Date.now();
  const iso = (ms) => new Date(ms).toISOString();

  const clients = [
    { id: 1, full_name: 'Иван Петров (тест)', email: 'ivan@example.com', phone: '+7 900 000-00-01', order_no: 'TST-1001' },
    { id: 2, full_name: 'Мария Смирнова (тест)', email: 'maria@example.com', phone: '+7 900 000-00-02', order_no: 'TST-1002' },
    { id: 3, full_name: 'Алексей Иванов (тест)', email: 'alex@example.com', phone: '+7 900 000-00-03', order_no: 'TST-1003' },
    { id: 4, full_name: 'Клиент с истёкшей ссылкой', email: 'old@example.com', phone: '', order_no: 'TST-0000' },
    { id: 5, full_name: 'Уже выигравший клиент', email: 'won@example.com', phone: '', order_no: 'TST-9999' },
  ];

  const tokens = [
    { token: TEST_TOKENS[0], client_id: 1, used: 0, prize_id: null, spun_at: null, expires_at: iso(now + 30 * 864e5) },
    { token: TEST_TOKENS[1], client_id: 2, used: 0, prize_id: null, spun_at: null, expires_at: iso(now + 30 * 864e5) },
    { token: TEST_TOKENS[2], client_id: 3, used: 0, prize_id: null, spun_at: null, expires_at: iso(now + 30 * 864e5) },
    { token: TEST_TOKENS[3], client_id: 4, used: 0, prize_id: null, spun_at: null, expires_at: iso(now - 864e5) }, // просрочен
    { token: TEST_TOKENS[4], client_id: 5, used: 1, prize_id: 5, spun_at: iso(now - 3600e3), expires_at: iso(now + 30 * 864e5) },
  ];

  return { prizes, clients, tokens, wins: [{ token: TEST_TOKENS[4], client_id: 5, prize_id: 5, at: iso(now - 3600e3) }] };
}

function loadDb() {
  try {
    const raw = localStorage.getItem(DB_KEY);
    if (raw) return JSON.parse(raw);
  } catch { /* ignore */ }
  const db = freshDb();
  saveDb(db);
  return db;
}

function saveDb(db) {
  try { localStorage.setItem(DB_KEY, JSON.stringify(db)); } catch { /* ignore */ }
}

export function resetMockDb() {
  saveDb(freshDb());
}

export const mockTestTokens = TEST_TOKENS;

/* ---------- имитация сетевой задержки ---------- */
const netDelay = (ms = 250) => new Promise((r) => setTimeout(r, ms + Math.random() * 150));

function httpError(message, status, code) {
  const err = new Error(message);
  err.status = status;
  err.code = code;
  return err;
}

/* ---------- API (контракт как у backend/public/api/public.php) ---------- */

export async function mockGetSegments() {
  await netDelay(120);
  const db = loadDb();
  return {
    ok: true,
    segments: db.prizes.map((p) => ({ id: p.id, name: p.name, color: p.color, image_path: null, description: p.description ?? null })),
  };
}

export async function mockGetStatus(token) {
  await netDelay();
  const db = loadDb();
  if (!/^[a-f0-9]{32}$/i.test(token || '')) {
    return { valid: false, reason: 'invalid_token' };
  }
  const tok = db.tokens.find((t) => t.token.toLowerCase() === token.toLowerCase());
  if (!tok) return { valid: false, reason: 'invalid_token' };
  if (new Date(tok.expires_at).getTime() < Date.now()) {
    return { valid: false, reason: 'expired' };
  }
  const client = db.clients.find((c) => c.id === tok.client_id);
  const base = {
    valid: true,
    used: !!tok.used,
    client: { name: client.full_name, order_no: client.order_no },
  };
  if (tok.used && tok.prize_id) {
    const prize = db.prizes.find((p) => p.id === tok.prize_id);
    base.win = {
      prize_id: prize.id,
      prize_name: prize.name,
      name: prize.name,
      color: prize.color,
      image_path: prize.image_path ?? null,
      description: prize.description ?? null,
      spun_at: tok.spun_at,
    };
  }
  return base;
}

/**
 * Тестовый режим: forcePrize — id приза, который ОБЯЗАТЕЛЬНО должен выпасть
 * (используется ссылками вида /#/spin/<token>?prize=<id> в баннере теста).
 */
export async function mockSpin(token, forcePrize = null) {
  await netDelay(400);
  const db = loadDb();
  const tok = db.tokens.find((t) => t.token.toLowerCase() === String(token).toLowerCase());
  if (!tok) throw httpError('Токен не найден или ссылка некорректна.', 404, 'not_found');
  if (new Date(tok.expires_at).getTime() < Date.now()) {
    throw httpError('Срок действия ссылки истёк.', 410, 'expired');
  }
  if (tok.used) throw httpError('Эта ссылка уже была использована.', 409, 'already_used');

  const available = db.prizes.filter((p) => p.stock > 0);
  if (!available.length) throw httpError('Призы закончились. Свяжитесь с менеджером.', 503, 'no_prizes');

  let winner = null;
  if (forcePrize != null && forcePrize !== '') {
    // Принудительный выбор конкретного приза (для тестирования каждого сектора)
    winner = db.prizes.find((p) => p.id === Number(forcePrize));
    if (!winner) throw httpError(`Приз с id=${forcePrize} не найден.`, 404, 'bad_prize');
    if (winner.stock <= 0) throw httpError(`Приз «${winner.name}» закончился (stock=0).`, 409, 'no_stock');
  } else {
    // Взвешенный случайный выбор пропорционально остатку (как pickWeighted в PHP)
    const total = available.reduce((s, p) => s + p.stock, 0);
    let r = Math.random() * total;
    winner = available[available.length - 1];
    for (const p of available) {
      r -= p.stock;
      if (r <= 0) break;
    }
  }

  winner.stock -= 1;
  tok.used = 1;
  tok.prize_id = winner.id;
  tok.spun_at = new Date().toISOString();
  db.wins.push({ token: tok.token, client_id: tok.client_id, prize_id: winner.id, at: tok.spun_at });
  saveDb(db);

  const client = db.clients.find((c) => c.id === tok.client_id);
  // Индекс сегмента в списке колеса (по порядку выдачи segments)
  const segmentIndex = db.prizes.findIndex((p) => p.id === winner.id);

  console.info(
    `[MOCK] Письмо менеджеру: клиент ${client.full_name} (${client.email}, заказ ${client.order_no}) выиграл «${winner.name}»`
  );

  return {
    ok: true,
    win: {
      prize_id: winner.id,
      name: winner.name,
      color: winner.color,
      segment_index: segmentIndex,
      image_path: winner.image_path ?? null,
      description: winner.description ?? null,
    },
    remaining_stock: Object.fromEntries(db.prizes.map((p) => [p.id, p.stock])),
  };
}

/** Создать новый тестовый токен (аналог генерации ссылки админом) */
export function mockCreateToken(name = 'Новый тестовый клиент') {
  const db = loadDb();
  const id = db.clients.length + 1;
  db.clients.push({ id, full_name: name, email: `test${id}@example.com`, phone: '', order_no: `TST-${1000 + id}` });
  const token = hex32();
  db.tokens.push({
    token,
    client_id: id,
    used: 0,
    prize_id: null,
    spun_at: null,
    expires_at: new Date(Date.now() + 30 * 864e5).toISOString(),
  });
  saveDb(db);
  return token;
}

/**
 * Тестовые токены по числу призов (создаются один раз и переживают сброс
 * до тех пор, пока база не пересоздана). Нужны для ссылок «гарантированно
 * выиграть приз X»: каждый токен одноразовый, поэтому на каждый сектор — свой.
 */
export function mockPrizeTokens() {
  const db = loadDb();
  const tokens = [];
  for (const p of db.prizes) {
    let t = db.tokens.find((x) => x.note === `prize-test:${p.id}` && !x.used);
    if (!t) {
      const cid = db.clients.length + 1;
      db.clients.push({
        id: cid,
        full_name: `Тест приза «${p.name}»`,
        email: `prize${p.id}@example.com`,
        phone: '',
        order_no: `PRZ-${p.id}`,
      });
      t = {
        token: hex32(),
        client_id: cid,
        used: 0,
        prize_id: null,
        spun_at: null,
        expires_at: new Date(Date.now() + 30 * 864e5).toISOString(),
        note: `prize-test:${p.id}`,
      };
      db.tokens.push(t);
    }
    tokens.push({ token: t.token, prizeId: p.id, name: p.name, color: p.color });
  }
  saveDb(db);
  return tokens;
}
