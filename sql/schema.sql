-- ============================================================
-- KRZMI "Колесо фортуны" — схема базы данных (MySQL 5.7+/8.0)
-- Создание: mysql -u root -p < sql/schema.sql
-- ============================================================

CREATE DATABASE IF NOT EXISTS krzmi_wheel
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE krzmi_wheel;

-- ------------------------------------------------------------
-- Призы (сегменты колеса). Количество задаёт администратор.
-- weight — дополнительный вес вероятности (по умолчанию 1),
-- итоговая вероятность = stock * weight / SUM(stock * weight)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS prizes (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(150) NOT NULL,             -- название приза
  description   VARCHAR(255) DEFAULT NULL,         -- короткое описание
  image_path    VARCHAR(255) DEFAULT NULL,         -- путь к картинке/иконке
  color         VARCHAR(9)  NOT NULL DEFAULT '#6C5CE7', -- цвет сегмента
  stock         INT NOT NULL DEFAULT 0,            -- остаток на складе
  initial_stock INT NOT NULL DEFAULT 0,            -- сколько задал админ
  weight        DECIMAL(6,3) NOT NULL DEFAULT 1.000, -- множитель вероятности
  is_active     TINYINT(1) NOT NULL DEFAULT 1,     -- участвует ли в колесе
  sort_order    INT NOT NULL DEFAULT 0,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Клиенты (создаются администратором при формировании ссылки)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clients (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name   VARCHAR(150) NOT NULL,
  email       VARCHAR(150) DEFAULT NULL,
  phone       VARCHAR(50)  DEFAULT NULL,
  order_no    VARCHAR(64)  DEFAULT NULL,           -- номер заказа
  comment     VARCHAR(255) DEFAULT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Токены доступа: индивидуальная ссылка, работает 1 раз
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tokens (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  token       CHAR(32) NOT NULL,                   -- токен в URL
  client_id   INT UNSIGNED NOT NULL,
  used        TINYINT(1) NOT NULL DEFAULT 0,       -- использован ли
  spun_at     DATETIME DEFAULT NULL,               -- когда крутили
  prize_id    INT UNSIGNED DEFAULT NULL,           -- что выпал
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME DEFAULT NULL,               -- срок действия (опц.)
  PRIMARY KEY (id),
  UNIQUE KEY uq_token (token),
  KEY idx_client (client_id),
  CONSTRAINT fk_tokens_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Записи о выигрышах (клиент + приз)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS wins (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  token_id    INT UNSIGNED NOT NULL,
  client_id   INT UNSIGNED NOT NULL,
  prize_id    INT UNSIGNED NOT NULL,
  prize_name  VARCHAR(150) NOT NULL,               -- снапшот на момент выигрыша
  emailed     TINYINT(1) NOT NULL DEFAULT 0,       -- уведомлено ли письмо
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_token_win (token_id),              -- одна крутка на токен
  KEY idx_client (client_id),
  CONSTRAINT fk_wins_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_wins_prize  FOREIGN KEY (prize_id)  REFERENCES prizes(id)  ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Журнал круток (для отладки/аналитики)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS spin_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  token_id   INT UNSIGNED DEFAULT NULL,
  client_id  INT UNSIGNED DEFAULT NULL,
  prize_id   INT UNSIGNED DEFAULT NULL,
  result     VARCHAR(50) NOT NULL,                 -- won / no_prizes / invalid_token ...
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Настройки приложения (email менеджера и т.п.)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
  skey       VARCHAR(64) NOT NULL,
  svalue     TEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (skey, svalue) VALUES
  ('manager_email', 'manager@krzmi.example'),
  ('site_title', 'Колесо фортуны KRZMI')
ON DUPLICATE KEY UPDATE svalue = VALUES(svalue);

-- ============================================================
-- Администраторы. Пароль по умолчанию: admin123
-- (bcrypt-хеш). ОБЯЗАТЕЛЬНО смените после первого входа!
-- Для генерации нового хеша: php -r "echo password_hash('newpass', PASSWORD_DEFAULT);"
-- ============================================================
CREATE TABLE IF NOT EXISTS admins (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username    VARCHAR(64) NOT NULL,
  password    VARCHAR(255) NOT NULL,               -- password_hash()
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO admins (username, password) VALUES
  ('admin', '$2y$10$iNwQE29YulXF4gJg87MxD.AXvcRIPMBY0XJ0q/fgVKH6oLQX3Uha2')
ON DUPLICATE KEY UPDATE username = VALUES(username);
-- ВНИМАНИЕ: если хеш выше не подходит вашему окружению, выполните
-- сгенерируйте новый: php scripts/create_admin.php admin <пароль> (или mysql: UPDATE admins SET password = ...)

-- ------------------------------------------------------------
-- Начальные призы (мерч завода KRZMI). Остаток задаёт админ.
-- ------------------------------------------------------------
INSERT INTO prizes (name, color, stock, initial_stock, sort_order) VALUES
  ('Банный халат',                    '#E74C3C', 2, 2, 1),
  ('Полотенце',         '#E67E22', 5, 5, 2),
  ('Термос',                          '#F1C40F', 5, 5, 3),
  ('Рюкзак',                          '#2ECC71', 3, 3, 4),
  ('Термокружка',                     '#1ABC9C', 8, 8, 5),
  ('Безрукавка',                      '#3498DB', 4, 4, 6),
  ('Шоппер',                          '#9B59B6', 6, 6, 7),
  ('Панно',                           '#8E44AD', 3, 3, 8),
  ('Шампанское',              '#C0392B', 1, 1, 9),
  ('Бутылочница',             '#7F8C8D', 2, 2, 10),
  ('Скидка 10%',              '#2980B9', 50, 50, 11),
  ('Худи',                            '#16A085', 4, 4, 12);

-- ------------------------------------------------------------
-- Миграция для УЖЕ установленных баз (выполнить один раз при обновлении):
--   ALTER TABLE prizes ADD COLUMN description VARCHAR(500) DEFAULT NULL AFTER name;
-- (в исходной схеме колонка description уже есть — правка нужна только старым инсталляциям)
-- ------------------------------------------------------------
