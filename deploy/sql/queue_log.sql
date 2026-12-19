-- Asterisk realtime ODBC with queue_adaptive_realtime=yes.
-- Pass the CDR database name printed by deploy/probe.sh (for example asteriskcdrdb or asterisk).
CREATE TABLE IF NOT EXISTS queue_log (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  time datetime(6) NOT NULL,
  callid varchar(80) NOT NULL DEFAULT '',
  queuename varchar(128) NOT NULL DEFAULT '',
  agent varchar(128) NOT NULL DEFAULT '',
  event varchar(32) NOT NULL DEFAULT '',
  data varchar(255) NOT NULL DEFAULT '',
  data1 varchar(128) NOT NULL DEFAULT '',
  data2 varchar(128) NOT NULL DEFAULT '',
  data3 varchar(128) NOT NULL DEFAULT '',
  data4 varchar(128) NOT NULL DEFAULT '',
  data5 varchar(128) NOT NULL DEFAULT '',
  KEY idx_time (time),
  KEY idx_callid (callid),
  KEY idx_queue_time (queuename, time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
