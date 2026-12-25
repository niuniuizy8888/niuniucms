# 2026-12-19 影片名索引改为完整索引（新装已并入 install.sql）
# 用途：后台「重复影片」按影片名分组。前缀索引 name(191) 用不上 GROUP BY，31.5 万部时 4.8 秒，完整索引后 0.36 秒。
# 一般不用手动执行：打开后台「重复影片」页时程序会自动在线改一次；自动改失败（日志里有 vod name index upgrade failed）时再手动执行。
# 在线 DDL，不锁表；表前缀非 nncms_ 时请替换。
ALTER TABLE `nncms_vod`
  DROP INDEX `idx_name`,
  ADD INDEX `idx_name` (`name`),
  ALGORITHM=INPLACE, LOCK=NONE;
