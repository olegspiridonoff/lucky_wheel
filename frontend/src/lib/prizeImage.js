/**
 * Разрешение картинки приза.
 * 1) Если у приза есть image_path (загружен администратором через API / из БД) —
 *    используем его: абсолютный URL оставляем как есть, относительный резолвим
 *    от base (frontend public или backend uploads).
 * 2) Иначе пробуем авто-подбор файла по имени из frontend/public/prizes/:
 *    кладём туда файлы вида prize-<id>.png или <slug-названия>.jpg — и картинка
 *    начнёт показываться в окне выигрыша без каких-либо изменений в БД.
 */

const BASES = import.meta.env.VITE_ASSET_BASE ? [import.meta.env.VITE_ASSET_BASE] : ['/'];

export function knownExtensions() {
  return ['png', 'webp', 'jpg', 'jpeg', 'svg'];
}

export function slugify(name = '') {
  const map = {
    а: 'a', б: 'b', в: 'v', г: 'g', д: 'd', е: 'e', ё: 'e', ж: 'zh', з: 'z',
    и: 'i', й: 'y', к: 'k', л: 'l', м: 'm', н: 'n', о: 'o', п: 'p', р: 'r',
    с: 's', т: 't', у: 'u', ф: 'f', х: 'kh', ц: 'ts', ч: 'ch', ш: 'sh',
    щ: 'sch', ъ: '', ы: 'y', ь: '', э: 'e', ю: 'yu', я: 'ya',
  };
  return name
    .toLowerCase()
    .split('')
    .map((ch) => (ch in map ? map[ch] : ch))
    .join('')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

function resolveRel(rel) {
  return BASES.map((b) => b.replace(/\/+$/, '') + '/' + rel.replace(/^\/+/, ''));
}

/** Кандидаты-URLы для авто-подбора по id и названию приза */
export function candidateUrls(prize) {
  if (!prize) return [];
  const out = [];
  if (prize.image_path) {
    if (/^https?:\/\//i.test(prize.image_path)) out.push(prize.image_path);
    else out.push(...resolveRel(prize.image_path));
  }
  if (prize.id) {
    for (const ext of knownExtensions()) {
      out.push(...resolveRel(`prizes/prize-${prize.id}.${ext}`));
    }
  }
  const slug = slugify(prize.name || '');
  if (slug) {
    for (const ext of knownExtensions()) {
      out.push(...resolveRel(`prizes/${slug}.${ext}`));
    }
  }
  return out;
}

/** Пробует загрузить кандидаты по очереди, возвращает первый успешный URL */
export function findPrizeImage(prize) {
  const urls = candidateUrls(prize);
  return new Promise((resolve) => {
    let i = 0;
    const tryNext = () => {
      if (i >= urls.length) return resolve(null);
      const url = urls[i++];
      const img = new Image();
      img.onload = () => resolve(url);
      img.onerror = () => tryNext();
      img.src = url;
    };
    tryNext();
  });
}
