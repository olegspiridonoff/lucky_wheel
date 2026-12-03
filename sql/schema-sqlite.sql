-- SQLite-версия схемы (dev без MySQL). Соответствует sql/schema.sql (MySQL).
-- Создаётся скриптом: php site/server-php/scripts/init_sqlite.php

CREATE TABLE IF NOT EXISTS prizes (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  name          TEXT    NOT NULL,
  description   TEXT,
  color         TEXT    NOT NULL DEFAULT '#6C5CE7',
  image_path    TEXT,
  stock         INTEGER NOT NULL DEFAULT 0,
  initial_stock INTEGER NOT NULL DEFAULT 0,
  weight        REAL    NOT NULL DEFAULT 1.0,
  is_active     INTEGER NOT NULL DEFAULT 1,
  sort_order    INTEGER NOT NULL DEFAULT 0,
  created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS clients (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  full_name  TEXT    NOT NULL,
  email      TEXT,
  phone      TEXT,
  order_no   TEXT,
  comment    TEXT,
  created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS tokens (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  token      TEXT    NOT NULL UNIQUE,
  client_id  INTEGER NOT NULL REFERENCES clients(id) ON DELETE CASCADE,
  used       INTEGER NOT NULL DEFAULT 0,
  prize_id   INTEGER REFERENCES prizes(id),
  spun_at    TEXT,
  expires_at TEXT,
  note       TEXT,
  created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS wins (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  token_id   INTEGER NOT NULL REFERENCES tokens(id),
  client_id  INTEGER NOT NULL REFERENCES clients(id),
  prize_id   INTEGER NOT NULL REFERENCES prizes(id),
  emailed    INTEGER NOT NULL DEFAULT 0,
  created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS admins (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  username      TEXT NOT NULL UNIQUE,
  password       TEXT NOT NULL,
  created_at    TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS settings (
  skey   TEXT PRIMARY KEY,
  svalue TEXT
);
