-- 存量站点幂等升级脚本：将 cache / kv 表从 3 字节 utf8(utf8mb3) 升级为 utf8mb4
-- 若站点表前缀非默认的 niuniucms_，执行前请将表名前缀替换为 data/config.php 中的 tablepre。
-- 重复执行幂等安全，可消除含 4 字节 Emoji 内容写入 kv / MySQL 缓存兜底层时的 1366 报错。

ALTER TABLE `niuniucms_cache` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
ALTER TABLE `niuniucms_kv` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
