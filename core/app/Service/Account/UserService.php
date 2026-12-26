<?php
namespace App\Service\Account;

class UserService
{
    private static $g_static_users = array();

    private const LOGIN_COLS = array(
        'uid', 'gid', 'email', 'username', 'password', 'salt',
        'create_date', 'login_date', 'login_ip', 'logins', 'create_ip',
        'likes', 'get_likes', 'favorites', 'get_favorites', 'invitations', 'invitation_useds',
    );

    /**
     * 新增用户：底层 insert 撞唯一键失败时可能返回 0，此处统一归一为 FALSE 且不递增运营计数。
     *
     * @return int|false
     */
    public static function create(array $data)
    {
        $result = \App\Repository\RepositoryFactory::user()->insert($data);
        if (FALSE === $result || (int)$result < 1) {
            return FALSE;
        }
        runtime_set('users+', 1);
        runtime_set('todayusers+', 1);
        return $result;
    }

    /**
     * 更新用户并失效关联缓存；密码或 salt 变更时吊销该用户其他会话。
     *
     * @return int|false
     */
    public static function update($uid, array $data)
    {
        if (empty($uid)) return FALSE;
        $cur = self::read($uid);
        $result = \App\Repository\RepositoryFactory::user()->update(array('uid' => $uid), $data);
        if (FALSE === $result) return FALSE;
        foreach (array('email' => 'user_email_', 'username' => 'user_name_') as $field => $prefix) {
            if (!empty($cur[$field])) cache_delete($prefix . md5($cur[$field]));
            if (!empty($data[$field])) cache_delete($prefix . md5($data[$field]));
        }
        cache_delete('user-' . $uid);
        unset(self::$g_static_users[$uid]);
        $gidChanged = isset($data['gid']) && is_array($cur) && isset($cur['gid']) && intval($data['gid']) !== intval($cur['gid']);
        if (isset($data['password']) || isset($data['salt']) || $gidChanged) {
            $curSid = (PHP_SESSION_ACTIVE === session_status()) ? (string)session_id() : '';
            // 改密保留当前发起会话，而角色/用户组变更（尤其后台将他人降权）销毁目标用户的其他活动会话并轮换免登录令牌
            $keepSid = ($gidChanged && intval(_SESSION('uid')) !== intval($uid)) ? '' : $curSid;
            \App\Service\Account\SessionService::destroyByUid((int)$uid, $keepSid);
            if ($gidChanged) {
                \App\Service\Account\UserAuthService::revokeTokens((int)$uid);
            }
        }
        return $result;
    }

    public static function read($uid): array
    {
        $uid = intval($uid);
        if (empty($uid)) return array();
        if (isset(self::$g_static_users[$uid])) return self::$g_static_users[$uid];
        $key = 'user-' . $uid;
        $user = cache_get($key);
        if (NULL === $user) {
            $user = \App\Repository\RepositoryFactory::user()->findOne(array('uid' => $uid));
            if ($user) {
                self::format($user);
                cache_set($key, $user, 3600);
            }
        }
        // 组名不跟用户一起缓存：用户组改名后立即生效
        if (is_array($user) && $user) $user['groupname'] = \App\Service\Account\GroupService::name($user['gid']);
        self::$g_static_users[$uid] = is_array($user) ? $user : array();
        return self::$g_static_users[$uid];
    }

    /** @return int|false */
    public static function delete($uid)
    {
        $user = self::read($uid);
        if (empty($user)) return FALSE;
        if (!empty($user['email'])) cache_delete('user_email_' . md5($user['email']));
        if (!empty($user['username'])) cache_delete('user_name_' . md5($user['username']));
        $result = \App\Repository\RepositoryFactory::user()->delete(array('uid' => $uid));
        if (FALSE === $result) return FALSE;
        cache_delete('user-' . $uid);
        if (isset(self::$g_static_users[$uid])) unset(self::$g_static_users[$uid]);
        \App\Service\Account\SessionService::destroyByUid((int)$uid, '');
        runtime_set('users-', 1);
        return $result;
    }

    public static function find(array $cond = array(), array $orderby = array(), int $page = 1, int $pagesize = 20): ?array
    {
        $userlist = \App\Repository\RepositoryFactory::user()->find($cond, $orderby, $page, $pagesize, 'uid');
        if (!$userlist) return NULL;
        foreach ($userlist as &$user) {
            self::format($user);
            self::$g_static_users[$user['uid']] = $user;
        }
        unset($user);
        return $userlist;
    }

    /** 登录与找回密码始终直读主库，避免排序规则与缓存别名造成账户串行 */
    public static function readByEmail(string $email): ?array
    {
        return self::readForLogin('email', $email);
    }

    public static function readByUsername(string $username): ?array
    {
        return self::readForLogin('username', $username);
    }

    private static function readForLogin(string $field, string $value): ?array
    {
        $db = _SERVER('db');
        try {
            $pdo = $db->connect();
            if (!$pdo) return NULL;
            $cols = implode(', ', array_map(array($db, 'qi'), self::LOGIN_COLS));
            $stmt = $pdo->prepare('SELECT ' . $cols . ' FROM ' . $db->qi($db->tablepre . 'user')
                . ' WHERE ' . $db->qi($field) . ' = ? LIMIT 1');
            $stmt->execute(array($value));
            $user = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$user) return NULL;
            self::format($user);
            self::$g_static_users[$user['uid']] = $user;
            return $user;
        } catch (\PDOException $e) {
            xn_log('credential read failed: ' . $e->getCode(), 'db_error');
            return NULL;
        }
    }

    public static function maxId(): int
    {
        return \App\Repository\RepositoryFactory::user()->maxId('uid');
    }

    public static function guest(): array
    {
        static $guest = NULL;
        if ($guest) return $guest;
        $guest = array(
            'uid' => 0,
            'gid' => 0,
            'groupname' => lang('guest_group'),
            'username' => lang('guest'),
            'create_ip_fmt' => '',
            'create_date_fmt' => '',
            'login_date_fmt' => '',
            'email' => '',
        );
        return $guest;
    }

    /** 剥除密码、邮箱、IP 等敏感字段，供对外展示使用 */
    public static function safeInfo(array $user): array
    {
        unset(
            $user['password'], $user['credits'], $user['golds'], $user['money'], $user['email'],
            $user['salt'], $user['password_sms'], $user['idnumber'], $user['realname'], $user['qq'],
            $user['mobile'], $user['create_ip'], $user['create_ip_fmt'], $user['create_date'],
            $user['create_date_fmt'], $user['login_ip'], $user['login_date'], $user['login_ip_fmt'],
            $user['login_date_fmt'], $user['logins'], $user['avatar_path']
        );
        return $user;
    }

    public static function format(&$user): void
    {
        if (empty($user)) return;
        $user['create_ip_fmt'] = safe_long2ip($user['create_ip']);
        $user['create_date_fmt'] = empty($user['create_date']) ? '0000-00-00' : date('Y-m-d', $user['create_date']);
        $user['login_ip_fmt'] = safe_long2ip($user['login_ip']);
        $user['login_date_fmt'] = empty($user['login_date']) ? '0000-00-00' : date('Y-m-d', $user['login_date']);
        $user['groupname'] = \App\Service\Account\GroupService::name($user['gid']);
        $onlinelist = \App\Service\Account\SessionService::onlineUserListCache();
        $user['online_status'] = isset($onlinelist[$user['uid']]) ? 1 : 0;
        // 本站没有公开的用户主页（原先的 ?user-<uid>.html 打开是 404），接口字段保留，改为指向会员中心
        $user['url'] = url('member', '', FALSE);
    }
}
