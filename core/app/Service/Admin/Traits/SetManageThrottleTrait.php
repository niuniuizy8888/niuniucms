<?php
namespace App\Service\Admin\Traits;

/**
 * 限速设置（throttlePage/saveThrottle）（从 SetManageService 拆分，Trait 组合）
 *
 * 修复（真机实测「保存」HTTP 500 空响应体）：本 Trait 通篇调用 `param_int()`
 * ——**该函数在本仓根本不存在**（只有 `param()`/`param_force()` 与后台的 `admin_param_int()`），
 * 而它在 `App\Service\Admin\Traits` 命名空间下不会被回退到全局 ⇒ 每次保存都
 * `Call to undefined function App\Service\Admin\Traits\param_int()` 致命错误
 * （日志 runtime/log 下的 php_fatal 通道，页面表现为 500 空响应，看起来像"点了没反应"）。
 * 统一改用后台助手 `admin_param_int()`（签名一致：key/default/min/max，且会夹紧范围）。
 */
trait SetManageThrottleTrait
{
    /** 当前的限流设置：出厂默认值打底，throttle.php 写明的键覆盖 */
    private static function throttleConfig(): array
    {
        $file = \nncms_runtime_path('throttle.php');
        $saved = is_file($file) ? include $file : array();
        return array_merge(\App\Middleware\ThrottleMiddleware::defaults(), is_array($saved) ? $saved : array());
    }

    /**
     * 限速设置页面数据
     */
    public static function throttlePage(int $uid): array
    {
        $throttle = self::throttleConfig();
        // 登录限流（同 IP 尝试次数/窗口）：前后台登录均经 login_rate_limits() 读取同一份设置
        $loginThrottle = array(
            'max' => intval($throttle['login_max']),
            'window' => intval($throttle['login_window']),
        );

        return array(
            'header' => array(
                'title' => '限速设置',
            ),
            'throttle' => $throttle,
            'login_throttle' => $loginThrottle,
            'input' => array(
                'enable' => form_radio('enable', array('1' => '开启', '0' => '关闭'), $throttle['enable'] ? 1 : 0),
                'session_limit' => form_text('session_limit', $throttle['session_limit']),
                'session_window' => form_text('session_window', $throttle['session_window']),
                'ip_limit' => form_text('ip_limit', $throttle['ip_limit']),
                'ip_window' => form_text('ip_window', $throttle['ip_window']),
                'login_max' => form_text('login_max', $loginThrottle['max']),
                'login_window' => form_text('login_window', $loginThrottle['window']),
                'register_max' => form_text('register_max', $throttle['register_max']),
                'register_window' => form_text('register_window', $throttle['register_window']),
                'verify_blacklist' => form_radio('verify_blacklist', array('1' => '开启', '0' => '关闭'), $throttle['verify_blacklist'] ? 1 : 0),
                'verify_robot' => form_radio('verify_robot', array('1' => '开启', '0' => '关闭'), $throttle['verify_robot'] ? 1 : 0),
                'bot_list' => form_textarea('bot_list', implode("\n", (array)$throttle['bot_list']), '', '100%', 80),
                // api.php 机器通道：令牌豁免 + 无/错令牌的洪水窗口
                'api_token_exempt' => form_radio('api_token_exempt', array('1' => '开启', '0' => '关闭'), $throttle['api_token_exempt'] ? 1 : 0),
                'api_limit' => form_text('api_limit', $throttle['api_limit']),
                'api_window' => form_text('api_window', $throttle['api_window']),
            ),
            'safe_token' => bull_token_set($uid, 'admin_throttle'),
        );
    }

    /**
     * 保存限速设置
     */
    public static function saveThrottle(int $uid): array
    {
        self::verifyToken($uid, 'admin_throttle');

        // 读取当前配置；表单没有提交的项按出厂默认值保存
        $default = \App\Middleware\ThrottleMiddleware::defaults();
        $throttle = self::throttleConfig();
        $throttleFile = \nncms_runtime_path_w('throttle.php');

        // 更新 throttle.php
        $throttle['enable'] = admin_param_int('enable', (int)$default['enable']) ? true : false;
        $throttle['session_limit'] = admin_param_int('session_limit', $default['session_limit'], 1, 10000);
        $throttle['session_window'] = admin_param_int('session_window', $default['session_window'], 10, 86400);
        $throttle['ip_limit'] = admin_param_int('ip_limit', $default['ip_limit'], 1, 10000);
        $throttle['ip_window'] = admin_param_int('ip_window', $default['ip_window'], 10, 86400);
        $throttle['verify_blacklist'] = admin_param_int('verify_blacklist', (int)$default['verify_blacklist']) ? true : false;
        $throttle['verify_robot'] = admin_param_int('verify_robot', (int)$default['verify_robot']) ? true : false;

        $botListText = (string)param('bot_list', '', FALSE);
        $botLines = array_slice(explode("\n", str_replace("\r", '', $botListText)), 0, 200);
        $botList = array();
        foreach ($botLines as $line) {
            $line = trim(substr($line, 0, 100));
            if ($line !== '' && preg_match('/^[A-Za-z0-9._\-\/ ]{2,100}$/', $line)) {
                $botList[] = $line;
            }
        }
        $throttle['bot_list'] = $botList ? array_values(array_unique($botList)) : $default['bot_list'];

        // URL 名称与扩展名不能证明请求是后台或静态资源，移除旧的宽泛豁免配置。
        unset($throttle['url_prefix_allow'], $throttle['static_ext']);

        // api.php 机器通道：令牌豁免 + 洪水窗口。
        // 关掉 api_token_exempt 会让商店 rsync-task worker 的逐页回调撞 429（任务转 error），
        // 故此处**默认保持开启**：只有显式提交 0 才关。
        $throttle['api_token_exempt'] = admin_param_int('api_token_exempt', (int)$default['api_token_exempt']) ? true : false;
        $throttle['api_limit'] = admin_param_int('api_limit', $default['api_limit'], 1, 100000);
        $throttle['api_window'] = admin_param_int('api_window', $default['api_window'], 10, 86400);

        // 登录/注册限流与其余项同落 throttle.php（运行时可写配置）。
        // 不再改写 core/config/route_meta.php：core/ 部署只读，且 var_export 回写会冲掉该文件注释。
        $loginMax = admin_param_int('login_max', $default['login_max'], 1, 10000);
        $loginWindow = admin_param_int('login_window', $default['login_window'], 10, 86400);
        $throttle['login_max'] = $loginMax;
        $throttle['login_window'] = $loginWindow;
        $throttle['register_max'] = admin_param_int('register_max', $default['register_max'], 1, 10000);
        $throttle['register_window'] = admin_param_int('register_window', $default['register_window'], 10, 86400);

        $content = "<?php\nreturn " . var_export($throttle, true) . ";\n";
        $written = file_put_contents_try($throttleFile, $content);
        if (false === $written || $written !== strlen($content)) {
            xn_log('throttle save failed: ' . basename($throttleFile) . ' not writable', 'error');
            return array('code' => -1, 'message' => '保存限速配置失败（配置文件不可写）');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($throttleFile, true);
        }

        cache_delete('throttle_config');
        admin_audit_log('throttle_save', array(
            'enable' => $throttle['enable'] ? 1 : 0,
            'ip_limit' => $throttle['ip_limit'],
            'login_max' => $loginMax,
            'api_token_exempt' => $throttle['api_token_exempt'] ? 1 : 0,
            'api_limit' => $throttle['api_limit'],
        ));

        return array('code' => 0, 'message' => '保存成功');
    }
}
