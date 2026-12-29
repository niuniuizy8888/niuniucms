<?php
!defined('DEBUG') and exit('Access Denied.');

// hook admin_set_start.php
FALSE === group_access($gid, 'manageset') and message(1, lang('user_group_insufficient_privilege'));
$action = param(1);
switch ($action) {
    case 'set':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::websitePage($conf, $config, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveWebsite($config, $uid, intval($gid));
            message($result['code'], $result['message']);
        }
        break;
    case 'route':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::routePage($conf, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_route.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveRoutes($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'player_add':
        if ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::playerAdd($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'player':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::playerPage($conf, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_player.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::savePlayer($uid);
            message($result['code'], $result['message'], $result['extra'] ?? array());
        }
        break;
    case 'danmu':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::danmuPage($conf, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_danmu.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveDanmu($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'op':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::opPage($conf), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_op.html');
        }
        break;
    case 'rw':
        // 安全加固：伪静态设置会物理改写 config.php 的 path / cookie_path / url_rewrite_on，仅限超级管理员
        1 !== intval($gid) and message(1, '仅超级管理员可以修改伪静态与路径配置');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::rewritePage($conf, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_rw.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveRewrite($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'authkey':
        // 安全审查第 2 轮：后台一键更换 auth_key——仅超级管理员组（gid=1），CSRF 场景令牌 + 二次确认
        1 !== intval($gid) and message(1, '仅超级管理员可以更换 auth_key');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::authKeyPage($uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_authkey.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::rotateAuthKey($uid);
            message($result['code'], $result['message'], $result['extra'] ?? array());
        }
        break;
    case 'cache':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::cachePage($uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_cache.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::clearCache($conf, $uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'upgrade':
        // 上线前审计 AUTH-03：升级包覆盖全站代码——仅超级管理员（与 authkey 同门禁）
        1 !== intval($gid) and message(1, '仅超级管理员可以执行系统升级');
        $_op = admin_param_text('op', '', 16);
        if ('GET' == $method && in_array($_op, array('check', 'status'), true)) {
            // 查商店最多要等十几秒、升级时每隔两秒查一次进度，都不该占着会话锁让其他后台页面排队
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            admin_json_out('check' === $_op
                ? \App\Service\Admin\SetManageService::upgradeCheck(1 === admin_param_int('force'), (string)$version, $conf)
                : \App\Service\Admin\SetManageService::upgradeStatus((string)$conf['cache_path']));
        } elseif ('POST' == $method && 1 == admin_param_int('type')) {
            $_answered = false;
            $_status_url = url('set-upgrade', array('op' => 'status'), TRUE);
            $result = \App\Service\Admin\SetManageService::upgrade($uid, (string)$conf['cache_path'], array(
                'repair' => 1 === admin_param_int('repair'),
                'confirm_migration' => 1 === admin_param_int('confirm_migration'),
                // 拿到升级锁后先回复浏览器，下载和替换留在后台继续：php-fpm 的 request_terminate_timeout（面板常设 100 秒）
                // 只管还没有回复的请求，不提前回复的话慢线路上会被强行结束，站点停在半新半旧。
                // 没有 fastcgi_finish_request 的环境照旧等升级做完再回复
                'on_locked' => static function () use (&$_answered, $_status_url): void {
                    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                    if (!function_exists('fastcgi_finish_request')) return;
                    for ($_i = ob_get_level(); $_i > 0; $_i--) @ob_end_clean();
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(array('code' => 0, 'message' => '', 'started' => true, 'status_url' => $_status_url), JSON_UNESCAPED_SLASHES);
                    $_answered = fastcgi_finish_request();
                },
            ));
            // 已经回复过：结果在状态文件里，页面自己来查
            if ($_answered) exit;
            message($result['code'], $result['message'], $result['extra']);
        } else {
            extract(\App\Service\Admin\SetManageService::upgradePage($uid, (string)$version, $conf), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_upgrade.html');
        }
        break;
    case 'seo':
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::seoPage($uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_seo.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveSeo($conf, $uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'rep':
        // 上线前审计 AUTH-03：全站地址替换影响播放源——仅超级管理员
        1 !== intval($gid) and message(1, '仅超级管理员可以执行地址替换');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::repPage(intval($uid)), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_rep.html');
        } elseif ('POST' == $method) {
            // do=submit（默认）：老域名 → 新域名 下发给商店（登记 + 触发 worker 全站推送）
            // do=pull：从商店拉取最近 30 天替换并**本地应用**（内网部署用；商店推送按 M4 拒私网目标）
            if ('pull' === admin_param_text('do', '', 10)) {
                $result = \App\Service\Admin\SetManageService::replacePull(intval($uid));
            } else {
                $result = \App\Service\Admin\SetManageService::replaceSubmit(intval($uid));
            }
            message($result['code'], $result['message']);
        }
        break;
    case 'rm':
        // 上线前审计 AUTH-03：清空全站数据——仅超级管理员 + 确认词
        1 !== intval($gid) and message(1, '仅超级管理员可以清空全站数据');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::clearDataPage($uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_rm.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::clearData($conf, $uid);
            message($result['code'], $result['message'], $result['extra'] ?? array());
        }
        break;
    case 'domain':
        // 上线前审计 AUTH-03：站群域名配置影响 Host/站点隔离——仅超级管理员
        1 !== intval($gid) and message(1, '仅超级管理员可以管理站群域名');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::domainPage($uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_domain.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveDomain($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'domain_add':
        1 !== intval($gid) and message(1, '仅超级管理员可以管理站群域名');
        if ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::addDomain($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'domain_del':
        1 !== intval($gid) and message(1, '仅超级管理员可以管理站群域名');
        if ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::deleteDomain($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'es':
        // 安全加固：ES 地址配置与同步会向目标主机主动外发连接并推送片库，仅限超级管理员
        1 !== intval($gid) and message(1, '仅超级管理员可以配置与管理 Elasticsearch');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::esPage($conf, $uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_es.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveEs($uid);
            message($result['code'], $result['message']);
        }
        break;
    case 'es_on':
        1 !== intval($gid) and message(1, '仅超级管理员可以配置与管理 Elasticsearch');
        if ('POST' != $method) message(-1, lang('illegal_operation'));
        $result = \App\Service\Admin\SetManageService::toggleEs($uid);
        message($result['code'], $result['message']);
        break;
    case 'escreate':
        1 !== intval($gid) and message(1, '仅超级管理员可以配置与管理 Elasticsearch');
        if ('POST' != $method) message(-1, lang('illegal_operation'));
        $result = \App\Service\Admin\SetManageService::createEs($uid);
        message($result['code'], $result['message']);
        break;
    case 'esdel':
        1 !== intval($gid) and message(1, '仅超级管理员可以配置与管理 Elasticsearch');
        if ('POST' != $method) message(-1, lang('illegal_operation'));
        $result = \App\Service\Admin\SetManageService::deleteEs($uid);
        message($result['code'], $result['message']);
        break;
    case 'es_bulk':
        1 !== intval($gid) and message(1, '仅超级管理员可以配置与管理 Elasticsearch');
        if ('POST' != $method) message(-1, lang('illegal_operation'));
        $result = \App\Service\Admin\SetManageService::bulkEs($uid, _SERVER('db'));
        message($result['code'], $result['message']);
        break;
    case 'throttle':
        1 !== intval($gid) and message(1, '仅超级管理员可以修改限速与防暴破策略');
        if ('GET' == $method) {
            extract(\App\Service\Admin\SetManageService::throttlePage($uid), EXTR_SKIP);
            include _include(ADMIN_PATH . 'html/set_throttle.html');
        } elseif ('POST' == $method) {
            $result = \App\Service\Admin\SetManageService::saveThrottle($uid);
            message($result['code'], $result['message']);
        }
        break;
    default:
        message(-1, lang('data_malformation'));
        break;
}
