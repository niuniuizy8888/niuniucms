<?php
/**
 * 限流配置的仓库模板：直接沿用出厂默认值 throttle.default.php，要改阈值请用后台「设置 → 限速设置」。
 * 后台首次保存前，nncms_runtime_path_w() 会把本文件原样复制到 data/，所以在两个目录里都要找得到默认文件。
 */
return include (is_file(__DIR__ . '/throttle.default.php') ? __DIR__ : APP_PATH . 'core/config') . '/throttle.default.php';
