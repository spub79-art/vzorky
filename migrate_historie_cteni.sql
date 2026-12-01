-- Přečtení historie / chatů na plachtě (per user × vlákno)
CREATE TABLE IF NOT EXISTS historie_cteni (
  id_user INT NOT NULL,
  id_pozadavek INT NOT NULL,
  id_nabidka INT NOT NULL DEFAULT 0 COMMENT '0 = diskuze požadavku',
  last_seen_at DATETIME NOT NULL,
  PRIMARY KEY (id_user, id_pozadavek, id_nabidka),
  KEY idx_hc_user_req (id_user, id_pozadavek)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
