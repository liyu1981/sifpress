/**
 * ------------------------------------------------------------
 * API
 *
 * Protocol:
 *   ?p=sifpress/api&action=auth.login
 *   ?p=sifpress/api&action=pages.list
 *   ...
 *
 * Dotted action names; GET = read, POST = create, PATCH = partial
 * update, DELETE = delete. JSON bodies via read_json_body().
 * ------------------------------------------------------------
 */

/* ------------------------------------------------------------------ */
/* Validation helpers                                                 */
/* ------------------------------------------------------------------ */

function validate_slug(string $slug): array
{
    if ($slug === '' || mb_strlen($slug) > 64) {
        return ['must be 1-64 characters'];
    }

    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        return ['only lowercase letters, digits, and single hyphens'];
    }

    return [];
}

function validate_username(string $username): array
{
    if (mb_strlen($username) < 3 || mb_strlen($username) > 32) {
        return ['must be 3-32 characters'];
    }

    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $username)) {
        return ['letters, digits, dots, dashes, underscores; must start alphanumeric'];
    }

    return [];
}

function validate_password(string $password): array
{
    if (strlen($password) < 8) {
        return ['must be at least 8 characters'];
    }

    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        return ['must contain at least one letter and one digit'];
    }

    return [];
}

/**
 * Normalize a client datetime into 'YYYY-MM-DD HH:MM:SS' for storage.
 * Accepts the HTML datetime-local 'T' separator and an optional
 * seconds part. Returns '' for missing or invalid input.
 */
function normalize_datetime(mixed $value): string
{
    if (!is_string($value) || trim($value) === '') {
        return '';
    }

    $value = str_replace('T', ' ', trim($value));

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m)) {
        return '';
    }

    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return '';
    }

    return sprintf(
        '%04d-%02d-%02d %02d:%02d:%02d',
        (int) $m[1],
        (int) $m[2],
        (int) $m[3],
        (int) $m[4],
        (int) $m[5],
        (int) ($m[6] ?? '00')
    );
}

/* ------------------------------------------------------------------ */
/* Page helpers                                                       */
/* ------------------------------------------------------------------ */

/**
 * Fetch a page row joined with author display names, by id or slug.
 */
function fetch_page(int $id, ?string $slug = null): ?array
{
    $sql = 'SELECT p.*, cu.name AS created_by_name, uu.name AS updated_by_name
              FROM pages p
              LEFT JOIN users cu ON cu.id = p.created_by
              LEFT JOIN users uu ON uu.id = p.updated_by
             WHERE ';

    if ($slug !== null) {
        $stmt = db()->prepare($sql . 'p.slug = ?');
        $stmt->execute([$slug]);
    } else {
        $stmt = db()->prepare($sql . 'p.id = ?');
        $stmt->execute([$id]);
    }

    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * SQL clause (with named params) that restricts a pages query to rows the
 * current user may view: the owner, anyone the user has a grant on the
 * page for, and any page carrying a _guest_ grant (i.e. public). Admins
 * see everything. Returns an empty clause for admins.
 */
function view_filter_sql(): array
{
    $user = current_user();

    if ($user !== null && is_admin($user)) {
        return ['clause' => '', 'params' => []];
    }

    $uid = $user !== null ? (int) $user['id'] : -1;
    $guestId = guest_user_id();
    $ids = $guestId !== null ? [$guestId] : [];

    if ($uid > 0) {
        $ids[] = $uid;
    }

    $ids = array_values(array_unique($ids));
    $inParams = [];

    foreach ($ids as $i => $id) {
        $inParams[':vf' . $i] = $id;
    }

    $placeholders = implode(',', array_keys($inParams));
    $clause = '(p.created_by = :vfu OR EXISTS (
        SELECT 1 FROM page_grants vg
         WHERE vg.page_id = p.id AND vg.user_id IN (' . $placeholders . ')
    ))';

    return [
        'clause' => $clause,
        'params' => array_merge([':vfu' => $uid], $inParams),
    ];
}

/**
 * Give the _guest_ user a view grant on a page (the default for newly
 * created pages). No-op when the guest user is not seeded yet.
 */
function grant_default_guest_view(int $pageId, int $grantedBy): void
{
    $guestId = guest_user_id();

    if ($guestId === null) {
        return;
    }

    db()->prepare(
        'INSERT OR IGNORE INTO page_grants (page_id, user_id, granted_by, permission)
         VALUES (?, ?, ?, ?)'
    )->execute([$pageId, $guestId, $grantedBy, 'view']);
}

/**
 * Parse the `tags:` list out of a page's YAML front matter. Mirrors the
 * subset parsed on the client (lib/front-matter.ts): an inline array
 * `[a, b]` or a comma/space separated list, quoted items supported.
 * Returns a deduplicated list of non-empty tag strings.
 */
function front_matter_tags(string $content): array
{
    if (!preg_match('/^---[ \t]*\r?\n(.*?)\r?\n---[ \t]*(?:\r?\n|$)/s', $content, $match)) {
        return [];
    }

    foreach (preg_split('/\r?\n/', $match[1]) as $line) {
        $line = trim($line);

        if (!preg_match('/^tags[ \t]*:[ \t]*(.*)$/i', $line, $m)) {
            continue;
        }

        $value = trim($m[1]);
        $value = preg_split('/[ \t]+#/', $value, 2)[0];
        $tags = [];

        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            foreach (explode(',', substr($value, 1, -1)) as $item) {
                $item = trim(trim($item), "\"'");
                if ($item !== '') {
                    $tags[] = $item;
                }
            }
        } elseif ($value !== '') {
            foreach (preg_split('/[,\s]+/', $value) as $item) {
                $item = trim(trim($item), "\"'");
                if ($item !== '') {
                    $tags[] = $item;
                }
            }
        }

        return array_values(array_unique($tags));
    }

    return [];
}

/**
 * Public page payload; can_edit reflects the current user's rights.
 */
function page_payload(array $page): array
{
    $user = current_user();

    return [
        'id' => (int) $page['id'],
        'slug' => $page['slug'],
        'title' => $page['title'],
        'content_md' => $page['content_md'],
        'tags' => front_matter_tags($page['content_md']),
        'status' => $page['status'],
        'hide_from_search' => (int) ($page['hide_from_search'] ?? 0) === 1,
        'current_revision_id' => $page['current_revision_id'] ?? null,
        'created_by' => $page['created_by'] !== null ? (int) $page['created_by'] : null,
        'created_by_name' => (string) $page['created_by_name'],
        'updated_by' => $page['updated_by'] !== null ? (int) $page['updated_by'] : null,
        'updated_by_name' => (string) $page['updated_by_name'],
        'created_at' => $page['created_at'],
        'updated_at' => $page['updated_at'],
        'can_edit' => $user !== null && can_edit_page($user, (int) $page['id']),
        'seo' => page_seo($page),
    ];
}

/**
 * FTS5 search over pages. Returns a page_payload-shaped list with an
 * excerpt, or an empty list for short/empty queries.
 */
function search_pages(
    string $q,
    ?string $status,
    int $page = 1,
    int $perPage = 20,
    bool $includeHidden = false,
): array {
    $match = build_match($q);

    if ($match === '') {
        return ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage];
    }

    $where = 'pages_fts MATCH :match';
    $params = ['match' => $match];

    if ($status !== null) {
        $where .= ' AND p.status = :status';
        $params['status'] = $status;
    }

    if (!$includeHidden) {
        $where .= ' AND p.hide_from_search = 0';
    }

    $view = view_filter_sql();

    if ($view['clause'] !== '') {
        $where .= ' AND ' . $view['clause'];
        $params = array_merge($params, $view['params']);
    }

    $countStmt = db()->prepare(
        'SELECT COUNT(*) FROM pages_fts JOIN pages p ON p.id = pages_fts.rowid WHERE ' . $where
    );
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = 'SELECT p.id, p.slug, p.title, p.status, p.hide_from_search, p.created_by, p.updated_by,
                   p.created_at, p.updated_at, cu.name AS created_by_name,
                   uu.name AS updated_by_name,
                   snippet(pages_fts, 1, \'<mark>\', \'</mark>\', \'…\', 12) AS excerpt
              FROM pages_fts
              JOIN pages p ON p.id = pages_fts.rowid
              LEFT JOIN users cu ON cu.id = p.created_by
              LEFT JOIN users uu ON uu.id = p.updated_by
             WHERE ' . $where . '
             ORDER BY rank
             LIMIT :limit OFFSET :offset';

    $stmt = db()->prepare($sql);

    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }

    $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();
    $user = current_user();

    $items = array_map(static function (array $page) use ($user): array {
        return [
            'id' => (int) $page['id'],
            'slug' => $page['slug'],
            'title' => $page['title'],
            'excerpt' => (string) $page['excerpt'],
            'status' => $page['status'],
            'hide_from_search' => (int) $page['hide_from_search'] === 1,
            'created_by_name' => (string) $page['created_by_name'],
            'created_at' => $page['created_at'],
            'updated_at' => $page['updated_at'],
            'can_edit' => $user !== null && can_edit_page($user, (int) $page['id']),
        ];
    }, $rows);

    return [
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
    ];
}

/* ------------------------------------------------------------------ */
/* Revision helpers                                                   */
/* ------------------------------------------------------------------ */

/**
 * Compute a SHA1 revision hash from article fields.
 */
/**
 * Content-addressed revision id. Ownership and flags are page attributes, not
 * content, so they are deliberately excluded — otherwise handing an article to
 * an owner it already had would collide with the earlier revision.
 */
function compute_revision_hash(array $fields): string
{
    return sha1(implode('|', [
        $fields['slug'],
        $fields['title'],
        $fields['content_md'],
        $fields['created_at'],
    ]));
}

/**
 * Create a new revision for a page. Returns the revision_id (SHA1 hash).
 *
 * Revisions are content-addressed, so when an article returns to a state it
 * already had (edit, then edit back) the existing row is reused instead of
 * violating the unique revision_id — mirroring how `pages.revision.restore`
 * re-points current_revision_id at an existing revision.
 */
function create_revision(
    int $pageId,
    array $pageFields,
    string $parentIds,
    string $commitMessage,
    ?string $committedAt = null,
): string {
    $revisionId = compute_revision_hash($pageFields);

    $exists = db()->prepare('SELECT 1 FROM page_revisions WHERE page_id = ? AND revision_id = ?');
    $exists->execute([$pageId, $revisionId]);

    if ($exists->fetch() !== false) {
        return $revisionId;
    }

    $stmt = db()->prepare(
        'INSERT INTO page_revisions
            (page_id, revision_id, parent_ids, slug, title, content_md,
             created_by, created_at, committed_at, commit_message)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $pageId,
        $revisionId,
        $parentIds,
        $pageFields['slug'],
        $pageFields['title'],
        $pageFields['content_md'],
        $pageFields['created_by'],
        $pageFields['created_at'],
        $committedAt ?? date('Y-m-d H:i:s'),
        $commitMessage,
    ]);

    return $revisionId;
}

/**
 * Fetch a single revision by its SHA1 id.
 */
function fetch_revision(string $revisionId): ?array
{
    $stmt = db()->prepare(
        'SELECT r.*, u.name AS created_by_name
           FROM page_revisions r
           LEFT JOIN users u ON u.id = r.created_by
          WHERE r.revision_id = ?'
    );
    $stmt->execute([$revisionId]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * Revision payload for API responses.
 */
function revision_payload(array $revision): array
{
    return [
        'revision_id' => $revision['revision_id'],
        'page_id' => (int) $revision['page_id'],
        'parent_ids' => json_decode($revision['parent_ids'], true) ?? [],
        'slug' => $revision['slug'],
        'title' => $revision['title'],
        'content_md' => $revision['content_md'],
        'created_by' => $revision['created_by'] !== null ? (int) $revision['created_by'] : null,
        'created_by_name' => (string) ($revision['created_by_name'] ?? ''),
        'created_at' => $revision['created_at'],
        'committed_at' => $revision['committed_at'],
        'commit_message' => $revision['commit_message'],
    ];
}

/* ------------------------------------------------------------------ */
/* Action handlers                                                    */
/* ------------------------------------------------------------------ */

function api_auth_login(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $body = read_json_body();
    $username = trim((string) ($body['username'] ?? ''));
    $password = (string) ($body['password'] ?? '');

    if ($username === '' || $password === '') {
        json_response(['error' => 'username and password are required'], 422);
    }

    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $throttle = login_throttle_check($username, $ip);

    if ($throttle['locked']) {
        header('Retry-After: ' . $throttle['retry_after']);
        json_response([
            'error' => 'too many failed sign-in attempts, try again later',
            'retry_after' => $throttle['retry_after'],
        ], 429);
    }

    /*
     * Username or email both sign in; the address can be used as the
     * login credential. Collisions between the two namespaces are
     * prevented at create/update time.
     */
    $stmt = db()->prepare(
        'SELECT * FROM users WHERE (username = :u OR email = :u) AND is_active = 1'
    );
    $stmt->execute(['u' => $username]);
    $row = $stmt->fetch();

    $userId = $row === false ? null : (int) $row['id'];

    /*
     * Verify against a throwaway hash when the account does not exist (or is
     * the guest), so an unknown username costs the same wall-clock time as a
     * wrong password and cannot be told apart by timing.
     */
    $hash = $row === false || $row['username'] === '_guest_'
        ? AUTH_DUMMY_HASH
        : (string) $row['password_hash'];

    $valid = password_verify($password, $hash);

    if (!$valid || $row === false || $row['username'] === '_guest_') {
        login_attempt_record($username, $ip, $userId, false);
        json_response(['error' => 'invalid credentials'], 401);
    }

    /* Transparently upgrade the stored hash when PHP's default has moved on. */
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
    }

    login_attempt_record($username, $ip, $userId, true);
    create_session($userId);
    json_response(['user' => user_payload($userId)]);
}

function api_auth_logout(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_auth();
    destroy_session();
    json_response(['ok' => true]);
}

function api_auth_me(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = current_user();
    json_response(['user' => $user === null ? null : user_payload((int) $user['id'])]);
}

function api_auth_change_password(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();
    $body = read_json_body();
    $newPassword = (string) ($body['new_password'] ?? '');

    $errors = validate_password($newPassword);

    if ($errors !== []) {
        json_response([
            'error' => 'validation failed',
            'errors' => ['new_password' => $errors],
        ], 422);
    }

    if (!$user['must_change_password']) {
        $currentPassword = (string) ($body['current_password'] ?? '');
        $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $hash = $stmt->fetchColumn();

        if ($hash === false || !password_verify($currentPassword, $hash)) {
            json_response(['error' => 'current password is incorrect'], 422);
        }
    }

    $stmt = db()->prepare(
        'UPDATE users SET password_hash = ?, must_change_password = 0, updated_at = datetime(\'now\')
          WHERE id = ?'
    );
    $stmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $user['id']]);

    /*
     * Rotate this session's token and drop every other one: a password change
     * is the standard response to "I think I'm compromised", so it has to
     * actually kick out whoever else holds a cookie. The current device keeps
     * working with its fresh token.
     */
    $token = create_session((int) $user['id']);
    revoke_sessions((int) $user['id'], $token);

    json_response(['ok' => true]);
}

/**
 * Self-service profile edit: display name and/or email. Only the current
 * user's own row; email may be cleared (null) and doubles as a login
 * credential, so collisions against other usernames/emails are rejected.
 */
function api_auth_profile(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();
    $body = read_json_body();

    $sets = [];
    $params = [];
    $errors = [];

    if (array_key_exists('name', $body)) {
        $name = trim((string) $body['name']);

        if ($name === '') {
            $errors['name'] = ['required'];
        } elseif (mb_strlen($name) > 100) {
            $errors['name'] = ['must be at most 100 characters'];
        } else {
            $sets[] = 'name = :name';
            $params['name'] = $name;
        }
    }

    if (array_key_exists('email', $body)) {
        $email = $body['email'] === '' || $body['email'] === null
            ? null
            : trim((string) $body['email']);

        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = ['invalid email'];
        } elseif ($email !== $user['email'] && email_in_use($email, (int) $user['id'])) {
            $errors['email'] = ['already in use'];
        } elseif ($email !== $user['email']) {
            $sets[] = 'email = :email';
            $params['email'] = $email;
        }
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    if ($sets !== []) {
        $sets[] = 'updated_at = datetime(\'now\')';
        $params['id'] = $user['id'];
        db()->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id')
            ->execute($params);
    }

    json_response(['user' => user_payload((int) $user['id'])]);
}

/**
 * Avatar management for the current user.
 *
 *   POST   multipart ?p=sifpress/api&action=auth.avatar  (field: avatar)
 *   DELETE ?p=sifpress/api&action=auth.avatar            clears the avatar
 *
 * The image is validated by magic bytes (raster images only; SVG is
 * rejected) and capped at ASSET_MAX_AVATAR_BYTES. Clients downscale to a
 * small square before upload, so blobs stay tiny.
 */
function api_auth_avatar(string $method): never
{
    $user = require_auth();

    if ($method === 'DELETE') {
        db()->prepare(
            'UPDATE users SET avatar = NULL, avatar_mime = NULL, updated_at = datetime(\'now\')
              WHERE id = ?'
        )->execute([$user['id']]);

        json_response(['user' => user_payload((int) $user['id'])]);
    }

    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] === UPLOAD_ERR_NO_FILE) {
        json_response(['error' => 'avatar is required'], 422);
    }

    $file = $_FILES['avatar'];

    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        json_response(['error' => 'avatar too large'], 413);
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_response(['error' => 'upload failed'], 400);
    }

    if ((int) filesize($file['tmp_name']) > ASSET_MAX_AVATAR_BYTES) {
        json_response([
            'error' => 'avatar too large',
            'max_bytes' => ASSET_MAX_AVATAR_BYTES,
        ], 413);
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo !== false ? (string) finfo_file($finfo, $file['tmp_name']) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }

    if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
        json_response(['error' => 'unsupported image type'], 415);
    }

    $stmt = db()->prepare(
        'UPDATE users SET avatar = ?, avatar_mime = ?, updated_at = datetime(\'now\') WHERE id = ?'
    );
    $stmt->bindValue(1, file_get_contents($file['tmp_name']), PDO::PARAM_LOB);
    $stmt->bindValue(2, $mime);
    $stmt->bindValue(3, $user['id'], PDO::PARAM_INT);
    $stmt->execute();

    json_response(['user' => user_payload((int) $user['id'])]);
}

/**
 * Social providers a visitor may sign in with: enabled ones only, so the
 * login page can render its buttons without knowing any configuration.
 */
function api_auth_social_providers(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    json_response(['providers' => oauth_enabled_providers()]);
}

/**
 * Every supported provider with the current user's link state, so My Account
 * can render Connect / Disconnect. Includes disabled providers that are still
 * linked (the link must remain visible and removable).
 */
function api_auth_identities(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();

    $stmt = db()->prepare(
        'SELECT provider, email, created_at, last_used_at
           FROM user_identities WHERE user_id = ?'
    );
    $stmt->execute([(int) $user['id']]);
    $linked = [];

    foreach ($stmt->fetchAll() as $row) {
        $linked[(string) $row['provider']] = $row;
    }

    $providers = [];

    foreach (oauth_providers() as $id => $definition) {
        $row = $linked[$id] ?? null;

        $providers[] = [
            'id' => $id,
            'name' => $definition['name'],
            'enabled' => oauth_provider_enabled($id),
            'linked' => $row !== null,
            'email' => $row === null ? null : (string) $row['email'],
            'linked_at' => $row === null ? null : (string) $row['created_at'],
            'last_used_at' => $row === null || $row['last_used_at'] === null
                ? null
                : (string) $row['last_used_at'],
        ];
    }

    json_response(['providers' => $providers]);
}

/**
 * Remove one of the current user's own links. No password prompt: a link is
 * not a credential on its own (the password stays untouched), and every user
 * row keeps a password hash.
 */
function api_auth_unlink_identity(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();
    $body = read_json_body();
    $provider = trim((string) ($body['provider'] ?? ''));

    if (oauth_provider($provider) === null) {
        json_response(['error' => 'unknown provider'], 422);
    }

    $stmt = db()->prepare(
        'DELETE FROM user_identities WHERE user_id = ? AND provider = ?'
    );
    $stmt->execute([(int) $user['id'], $provider]);

    if ($stmt->rowCount() === 0) {
        json_response(['error' => 'not linked'], 404);
    }

    json_response(['ok' => true]);
}

/**
 * Social sign-in configuration, read-only: the credentials live in
 * sifpress_config.php (server infrastructure), so the admin UI only reports
 * what is configured, the effective callback URL and the snippet to paste.
 * The client secret is reported as a boolean, never echoed back.
 */
function api_social_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('settings.manage');
    json_response(['social' => social_settings_payload()]);
}

function api_system_status(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $v = db_version();

    json_response([
        'name' => APP_NAME,
        'api' => true,
        'migrate_required' => $v['applied'] !== $v['latest'],
        'version' => $v['applied'],
        'latest' => $v['latest'],
        'asset_limits' => [
            'image_max_bytes' => asset_effective_cap('image'),
            'video_max_bytes' => asset_effective_cap('video'),
            'thumb_max_bytes' => ASSET_THUMB_MAX_BYTES,
        ],
    ]);
}

function api_settings_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    json_response(['settings' => settings_payload()]);
}

function api_tracking_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    json_response(['tracking' => tracking_payload()]);
}

function api_tracking_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('settings.manage');

    $body = read_json_body();
    $rules = [
        'enabled'      => ['enum' => ['0', '1']],
        'provider'     => ['enum' => ['gtag', 'plausible', 'fathom', 'matomo', ''], 'max' => 32],
        'id'           => ['max' => 200],
        'script_url'   => ['max' => 500, 'url' => true],
        'anonymize_ip' => ['enum' => ['0', '1']],
    ];

    $sets = [];
    $errors = [];

    foreach ($rules as $key => $rule) {
        if (!array_key_exists($key, $body)) {
            continue;
        }

        $value = trim((string) $body[$key]);

        if (isset($rule['enum']) && !in_array($value, $rule['enum'], true)) {
            $errors[$key] = ['must be ' . implode(' or ', $rule['enum'])];
            continue;
        }

        if (isset($rule['url']) && $value !== '' && !filter_var($value, FILTER_VALIDATE_URL)) {
            $errors[$key] = ['invalid URL'];
            continue;
        }

        if (isset($rule['max']) && mb_strlen($value) > $rule['max']) {
            $errors[$key] = ['must be at most ' . $rule['max'] . ' characters'];
            continue;
        }

        $sets[$key] = $value;
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    foreach ($sets as $key => $value) {
        setting_set($key, $value);
    }

    json_response(['ok' => true]);
}

function api_settings_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('settings.manage');

    $body = read_json_body();
    $rules = [
        'site_name' => ['max' => 100],
        'site_description' => ['max' => 200],
        'site_url' => ['max' => 300, 'url' => true],
        'default_og_image' => ['max' => 300, 'url' => true],
        'twitter_handle' => ['max' => 32, 'handle' => true],
        'enable_sitemap' => ['enum' => ['0', '1']],
        'robots_content' => ['max' => 2000],
        'favicon_asset_id' => ['max' => 20],
        'apple_touch_icon_asset_id' => ['max' => 20],
        'active_sifront_id' => ['max' => 20],
    ];

    $sets = [];
    $errors = [];

    foreach ($rules as $key => $rule) {
        if (!array_key_exists($key, $body)) {
            continue;
        }

        $value = trim((string) $body[$key]);

        if (isset($rule['enum']) && !in_array($value, $rule['enum'], true)) {
            $errors[$key] = ['must be ' . implode(' or ', $rule['enum'])];
            continue;
        }

        if (isset($rule['handle']) && $value !== ''
            && !preg_match('/^@?[A-Za-z0-9_]{1,15}$/', $value)) {
            $errors[$key] = ['must be a Twitter handle (@name, letters/digits/underscore)'];
            continue;
        }

        if (isset($rule['url']) && $value !== '' && !filter_var($value, FILTER_VALIDATE_URL)) {
            $errors[$key] = ['invalid URL'];
            continue;
        }

        if (isset($rule['max']) && mb_strlen($value) > $rule['max']) {
            $errors[$key] = ['must be at most ' . $rule['max'] . ' characters'];
            continue;
        }

        $sets[$key] = $value;
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    foreach ($sets as $key => $value) {
        setting_set($key, $value);
    }

    if (isset($sets['favicon_asset_id']) || isset($sets['apple_touch_icon_asset_id'])) {
        $current = (string) setting_get('favicon_version', '0');
        setting_set('favicon_version', (string) ((int) $current + 1));
    }

    if (isset($sets['favicon_asset_id'])) {
        $favId = (int) $sets['favicon_asset_id'];
        if ($favId > 0) {
            $favRow = db()->query('SELECT mime FROM assets WHERE id = ' . $favId)->fetch();
            if ($favRow !== false) {
                setting_set('favicon_mime', (string) $favRow['mime']);
            }
        } else {
            setting_set('favicon_mime', 'image/svg+xml');
        }
    }

    json_response(['ok' => true]);
}

function api_pages_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $status = api_status_param();
    $page = max(1, (int) request_param('page', '1'));
    $perPage = min(100, max(1, (int) request_param('per_page', '20')));
    $tag = request_param('tag');

    $q = request_param('q');
    $includeHidden = api_include_hidden_param();

    if ($q !== null && trim($q) !== '') {
        json_response(search_pages(trim($q), $status, $page, $perPage, $includeHidden));
    }

    $view = view_filter_sql();
    $whereParts = [];
    $params = [];

    if ($status !== null) {
        $whereParts[] = 'p.status = :status';
        $params['status'] = $status;
    }

    if (!$includeHidden) {
        $whereParts[] = 'p.hide_from_search = 0';
    }

    if ($view['clause'] !== '') {
        $whereParts[] = $view['clause'];
    }

    $where = $whereParts === [] ? '' : 'WHERE ' . implode(' AND ', $whereParts);
    $params = array_merge($params, $view['params']);

    if ($tag !== null && trim($tag) !== '') {
        $tag = trim($tag);

        $stmt = db()->prepare(
            'SELECT p.*, cu.name AS created_by_name, uu.name AS updated_by_name
               FROM pages p
               LEFT JOIN users cu ON cu.id = p.created_by
               LEFT JOIN users uu ON uu.id = p.updated_by
               ' . $where . '
              ORDER BY p.created_at DESC, p.id DESC'
        );
        $stmt->execute($params);

        $filtered = array_values(array_filter(
            $stmt->fetchAll(),
            static fn (array $row): bool => in_array(
                $tag,
                front_matter_tags($row['content_md']),
                true
            )
        ));

        json_response([
            'items' => array_map(
                static fn (array $row): array => page_payload($row),
                array_slice($filtered, ($page - 1) * $perPage, $perPage)
            ),
            'total' => count($filtered),
            'page' => $page,
            'per_page' => $perPage,
        ]);
    }

    $stmt = db()->prepare('SELECT COUNT(*) FROM pages p ' . $where);
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    $sql = 'SELECT p.*, cu.name AS created_by_name, uu.name AS updated_by_name
              FROM pages p
              LEFT JOIN users cu ON cu.id = p.created_by
              LEFT JOIN users uu ON uu.id = p.updated_by
              ' . $where . '
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT :limit OFFSET :offset';

    $stmt = db()->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map(static fn (array $row): array => page_payload($row), $stmt->fetchAll());

    json_response([
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
    ]);
}

function api_status_param(): ?string
{
    $status = request_param('status');

    if ($status !== null && !in_array($status, ['draft', 'published'], true)) {
        json_response(['error' => 'invalid status'], 422);
    }

    if ($status !== null && $status === 'draft') {
        /*
         * Drafts are only visible to users who may write pages; a draft
         * listing never leaks to anonymous visitors or viewers.
         */
        $user = current_user();

        if ($user === null || !can((int) $user['id'], 'pages.write')) {
            $status = 'published';
        }
    }

    if ($status !== null) {
        return $status;
    }

    /*
     * No explicit status: users who may write pages get drafts alongside
     * published ones; everyone else sees published only. Public surfaces
     * (e.g. the home page) pass status=published explicitly so they stay
     * public even for editors.
     */
    $user = current_user();

    return $user !== null && can((int) $user['id'], 'pages.write') ? null : 'published';
}

/**
 * Whether the caller opted into listing hidden-from-search articles via
 * ?include_hidden=1. Only users who may write pages can opt in; everyone
 * else is always filtered, so the flag can never be used to unlist-bypass
 * a page.
 */
function api_include_hidden_param(): bool
{
    $raw = request_param('include_hidden');

    if ($raw === null || !in_array(strtolower($raw), ['1', 'true'], true)) {
        return false;
    }

    $user = current_user();

    return $user !== null && can((int) $user['id'], 'pages.write');
}

function api_pages_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $id = (int) request_param('id', '0');
    $slug = request_param('slug');
    $page = fetch_page($id, $slug);

    if ($page === null) {
        /*
         * Virtual demo page: when no real page occupies the reserved slug,
         * serve the shared markdown reference (see demo_page.php) so the
         * release artifact can show it without a DB row.
         */
        if ($slug !== null && $slug === DEMO_PAGE_SLUG) {
            json_response(['page' => demo_page_payload()]);
        }

        json_response(['error' => 'page not found'], 404);
    }

    if (!can_view_page(current_user(), $page)) {
        json_response(['error' => 'page not found'], 404);
    }

    /*
     * Drafts are never public: only users who may edit the page (author,
     * edit grant, or admin) can fetch one. Everyone else gets 404 so a
     * draft slug cannot be read by guessing its URL.
     */
    $user = current_user();

    if ($page['status'] === 'draft'
        && ($user === null || !can_edit_page($user, (int) $page['id']))) {
        json_response(['error' => 'page not found'], 404);
    }

    json_response(['page' => page_payload($page)]);
}

function api_pages_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $user = current_user();
    $body = read_json_body();

    $slug = trim((string) ($body['slug'] ?? ''));
    $title = trim((string) ($body['title'] ?? ''));
    $content = (string) ($body['content_md'] ?? '');
    $status = (string) ($body['status'] ?? 'draft');
    $hideFromSearch = !empty($body['hide_from_search']);
    $createdAt = normalize_datetime($body['created_at'] ?? '');
    $commitMessage = trim((string) ($body['commit_message'] ?? ''));

    $errors = [];

    $slugErrors = validate_slug($slug);
    if ($slugErrors !== []) {
        $errors['slug'] = $slugErrors;
    }

    if ($title === '') {
        $errors['title'] = ['required'];
    } elseif (mb_strlen($title) > 200) {
        $errors['title'] = ['must be at most 200 characters'];
    }

    if (strlen($content) > 1024 * 1024) {
        $errors['content_md'] = ['too large (max 1 MB)'];
    }

    if (!in_array($status, ['draft', 'published'], true)) {
        $errors['status'] = ['must be draft or published'];
    }

    if (array_key_exists('created_at', $body)
        && is_string($body['created_at'])
        && trim($body['created_at']) !== ''
        && $createdAt === '') {
        $errors['created_at'] = ['must be YYYY-MM-DD HH:MM(:SS)'];
    }

    if ($commitMessage === '') {
        $errors['commit_message'] = ['required'];
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    $stmt = db()->prepare('SELECT 1 FROM pages WHERE slug = ?');
    $stmt->execute([$slug]);
    if ($stmt->fetch() !== false) {
        json_response(['error' => 'slug already exists'], 409);
    }

    $createdAtValue = $createdAt !== '' ? $createdAt : date('Y-m-d H:i:s');

    $stmt = db()->prepare(
        'INSERT INTO pages (slug, title, content_md, status, hide_from_search,
                created_by, updated_by, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $slug,
        $title,
        $content,
        $status,
        $hideFromSearch ? 1 : 0,
        $user['id'],
        $user['id'],
        $createdAtValue,
        $createdAtValue,
    ]);

    $pageId = (int) db()->lastInsertId();
    grant_default_guest_view($pageId, $user['id']);

    $pageFields = [
        'slug' => $slug,
        'title' => $title,
        'content_md' => $content,
        'created_by' => $user['id'],
        'created_at' => $createdAtValue,
    ];
    $revisionId = create_revision($pageId, $pageFields, '[]', $commitMessage);

    db()->prepare('UPDATE pages SET current_revision_id = ? WHERE id = ?')
        ->execute([$revisionId, $pageId]);

    json_response(['page' => page_payload(fetch_page($pageId))], 201);
}

function api_pages_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $body = read_json_body();

    $id = (int) ($body['id'] ?? request_param('id', '0'));
    $page = fetch_page($id);

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    require_page_edit($page);

    $errors = [];

    $slug = array_key_exists('slug', $body) ? trim((string) $body['slug']) : $page['slug'];
    $title = array_key_exists('title', $body) ? trim((string) $body['title']) : $page['title'];
    $content = array_key_exists('content_md', $body) ? (string) $body['content_md'] : $page['content_md'];
    /*
     * Publish state is a page-level flag (pages.status); a content save
     * always inherits it so editing never republishes or unpublishes an
     * article. It is mutated only via pages.setFlags.
     */
    $status = $page['status'];
    $createdAt = array_key_exists('created_at', $body)
        ? normalize_datetime($body['created_at'])
        : $page['created_at'];
    /*
     * Optional override for the page's display timestamp. Empty (the field hint
     * says "leave empty to use the current time") falls back to the save time.
     */
    $updatedAt = array_key_exists('updated_at', $body)
        ? normalize_datetime($body['updated_at'])
        : '';
    $commitMessage = trim((string) ($body['commit_message'] ?? ''));

    /*
     * Ownership transfer. An admin may hand any article over; everyone else
     * may only transfer an article they currently own. The new owner must be
     * an active user who can write pages, otherwise the article would be
     * orphaned the moment it changes hands.
     */
    $ownerId = $page['created_by'] !== null ? (int) $page['created_by'] : null;
    $user = current_user();

    if (array_key_exists('created_by', $body)) {
        $requested = (int) $body['created_by'];

        if ($requested !== $ownerId) {
            $isOwner = $ownerId !== null && $user !== null && (int) $user['id'] === $ownerId;

            if ($user === null || (!is_admin($user) && !$isOwner)) {
                json_response([
                    'error' => 'forbidden',
                    'reason' => 'only the owner or an admin can change the owner',
                ], 403);
            }

            $ownerErrors = [];

            if ($requested <= 0) {
                $ownerErrors[] = 'required';
            } else {
                $stmt = db()->prepare('SELECT username, is_active FROM users WHERE id = ?');
                $stmt->execute([$requested]);
                $candidate = $stmt->fetch();

                if ($candidate === false) {
                    $ownerErrors[] = 'user not found';
                } elseif ((int) $candidate['is_active'] !== 1) {
                    $ownerErrors[] = 'user is inactive';
                } elseif ((string) $candidate['username'] === '_guest_') {
                    $ownerErrors[] = 'cannot be the guest user';
                } elseif (!can($requested, 'pages.write')) {
                    $ownerErrors[] = 'user cannot write pages';
                }
            }

            if ($ownerErrors !== []) {
                $errors['created_by'] = $ownerErrors;
            } else {
                $ownerId = $requested;
            }
        }
    }

    if (array_key_exists('slug', $body)) {
        $slugErrors = validate_slug($slug);
        if ($slugErrors !== []) {
            $errors['slug'] = $slugErrors;
        } else {
            $stmt = db()->prepare('SELECT 1 FROM pages WHERE slug = ? AND id <> ?');
            $stmt->execute([$slug, $id]);
            if ($stmt->fetch() !== false) {
                $errors['slug'] = ['already exists'];
            }
        }
    }

    if ($title === '') {
        $errors['title'] = ['required'];
    } elseif (mb_strlen($title) > 200) {
        $errors['title'] = ['must be at most 200 characters'];
    }

    if (strlen($content) > 1024 * 1024) {
        $errors['content_md'] = ['too large (max 1 MB)'];
    }

    if (array_key_exists('created_at', $body)
        && is_string($body['created_at'])
        && trim($body['created_at']) !== ''
        && $createdAt === '') {
        $errors['created_at'] = ['must be YYYY-MM-DD HH:MM(:SS)'];
    }

    if (array_key_exists('updated_at', $body)
        && is_string($body['updated_at'])
        && trim($body['updated_at']) !== ''
        && $updatedAt === '') {
        $errors['updated_at'] = ['must be YYYY-MM-DD HH:MM(:SS)'];
    }

    if ($commitMessage === '') {
        $errors['commit_message'] = ['required'];
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    $newFields = [
        'slug' => $slug,
        'title' => $title,
        'content_md' => $content,
        'created_by' => $ownerId,
        'created_at' => $createdAt,
    ];

    $newHash = compute_revision_hash($newFields);
    $currentHash = $page['current_revision_id'] ?? '';

    if ($newHash === $currentHash) {
        /*
         * Content unchanged. Ownership and an explicit updated-at override are
         * page attributes, so apply them without creating a revision (the
         * revision id is the content hash).
         */
        $currentOwner = $page['created_by'] !== null ? (int) $page['created_by'] : null;
        $touched = false;

        if ($ownerId !== $currentOwner) {
            db()->prepare('UPDATE pages SET created_by = ? WHERE id = ?')->execute([$ownerId, $id]);
            $touched = true;
        }

        if ($updatedAt !== '' && $updatedAt !== $page['updated_at']) {
            db()->prepare('UPDATE pages SET updated_at = ? WHERE id = ?')
                ->execute([$updatedAt, $id]);
            $touched = true;
        }

        if ($touched) {
            json_response(['page' => page_payload(fetch_page($id))]);
        }

        json_response(['page' => page_payload($page)]);
    }

    $parentIds = $currentHash !== '' ? json_encode([$currentHash]) : '[]';
    $now = date('Y-m-d H:i:s');
    $storedUpdatedAt = $updatedAt !== '' ? $updatedAt : $now;

    $revisionId = create_revision($id, $newFields, $parentIds, $commitMessage, $now);

    db()->prepare(
        'UPDATE pages SET slug = ?, title = ?, content_md = ?, status = ?,
               created_by = ?, created_at = ?, updated_at = ?, updated_by = ?,
               current_revision_id = ?
         WHERE id = ?'
    )->execute([
        $slug, $title, $content, $status, $ownerId, $createdAt, $storedUpdatedAt,
        current_user()['id'], $revisionId, $id,
    ]);

    json_response(['page' => page_payload(fetch_page($id))]);
}

/**
 * Candidate owners for a page: active users who can write pages (admins,
 * editors, or anyone holding an explicit pages.write grant). Only identity
 * fields are exposed. GET ?p=sifpress/api&action=pages.ownerCandidates&q=…
 */
function api_pages_owner_candidates(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');

    $q = trim((string) (request_param('q') ?? ''));
    $params = [
        'guest' => '_guest_',
        'perm1' => 'pages.write',
        'perm2' => 'pages.write',
    ];
    $like = '';

    if ($q !== '') {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $like = " AND (u.username LIKE :q ESCAPE '\\' OR u.name LIKE :q ESCAPE '\\')";
        $params['q'] = '%' . $escaped . '%';
    }

    $stmt = db()->prepare(
        'SELECT u.id, u.username, u.name
           FROM users u
          WHERE u.is_active = 1
            AND u.username <> :guest
            AND (
                  EXISTS (SELECT 1 FROM user_roles ur
                            JOIN role_permissions rp ON rp.role_id = ur.role_id
                            JOIN permissions p ON p.id = rp.permission_id
                           WHERE ur.user_id = u.id AND p.code = :perm1)
               OR EXISTS (SELECT 1 FROM user_permissions up
                            JOIN permissions p2 ON p2.id = up.permission_id
                           WHERE up.user_id = u.id AND p2.code = :perm2)
                )' . $like . '
          ORDER BY COALESCE(NULLIF(u.name, \'\'), u.username) COLLATE NOCASE
          LIMIT 20'
    );
    $stmt->execute($params);

    $users = [];

    foreach ($stmt->fetchAll() as $row) {
        $id = (int) $row['id'];
        $name = (string) $row['name'];
        $users[] = [
            'id' => $id,
            'username' => (string) $row['username'],
            'name' => $name !== '' ? $name : (string) $row['username'],
            'avatar_url' => route_path('sifpress/asset', ['user' => $id]),
        ];
    }

    json_response(['users' => $users]);
}

/**
 * Toggle page-level flags (publish state, hide-from-search). Flags are page
 * attributes, not content, so this never creates a revision and never
 * touches updated_at/updated_by.
 */
function api_pages_set_flags(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $body = read_json_body();

    $id = (int) ($body['id'] ?? request_param('id', '0'));
    $page = fetch_page($id);

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    require_page_edit($page);

    $status = $page['status'];
    $hideFromSearch = (int) ($page['hide_from_search'] ?? 0) === 1;
    $touched = false;

    if (array_key_exists('status', $body)) {
        $status = (string) $body['status'];

        if (!in_array($status, ['draft', 'published'], true)) {
            json_response(
                ['error' => 'validation failed', 'errors' => ['status' => ['must be draft or published']]],
                422
            );
        }

        $touched = true;
    }

    if (array_key_exists('hide_from_search', $body)) {
        $hideFromSearch = !empty($body['hide_from_search']);
        $touched = true;
    }

    if (!$touched) {
        json_response(
            ['error' => 'validation failed', 'errors' => ['flags' => ['no flags provided']]],
            422
        );
    }

    db()->prepare('UPDATE pages SET status = ?, hide_from_search = ? WHERE id = ?')
        ->execute([$status, $hideFromSearch ? 1 : 0, $page['id']]);

    json_response(['page' => page_payload(fetch_page((int) $page['id']))]);
}

function api_pages_delete(string $method): never
{
    if ($method !== 'DELETE') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.delete');

    $id = (int) request_param('id', '0');
    $page = fetch_page($id);

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    /*
     * Deletion is ownership-aware: only the author (or an admin) may
     * delete a page, even though editors hold the pages.delete
     * permission. Editors can still edit pages they have a grant for.
     */
    $user = current_user();

    if (!is_admin($user) && (int) $page['created_by'] !== (int) $user['id']) {
        json_response(['error' => 'forbidden'], 403);
    }

    $stmt = db()->prepare('DELETE FROM pages WHERE id = ?');
    $stmt->execute([$id]);

    json_response(['ok' => true]);
}

function api_pages_search(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $page = max(1, (int) request_param('page', '1'));
    $perPage = min(100, max(1, (int) request_param('per_page', '20')));

    json_response(
        search_pages(
            trim((string) request_param('q', '')),
            api_status_param(),
            $page,
            $perPage,
            api_include_hidden_param()
        )
    );
}

function api_pages_revisions(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.read');

    $pageId = (int) request_param('page_id', '0');
    $page = fetch_page($pageId);

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    $stmt = db()->prepare(
        'SELECT r.*, u.name AS created_by_name
           FROM page_revisions r
           LEFT JOIN users u ON u.id = r.created_by
          WHERE r.page_id = ?
          ORDER BY r.committed_at DESC, r.id DESC'
    );
    $stmt->execute([$pageId]);
    $rows = $stmt->fetchAll();

    $items = array_map('revision_payload', $rows);

    json_response(['items' => $items, 'total' => count($items)]);
}

function api_pages_revision_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.read');

    $revisionId = (string) request_param('revision_id', '');

    if ($revisionId === '') {
        json_response(['error' => 'revision_id required'], 422);
    }

    $revision = fetch_revision($revisionId);

    if ($revision === null) {
        json_response(['error' => 'revision not found'], 404);
    }

    $page = fetch_page((int) $revision['page_id']);

    json_response([
        'revision' => revision_payload($revision),
        'page' => $page !== null ? page_payload($page) : null,
    ]);
}

/**
 * Line-level diff between two strings.
 * Returns an array of ['type' => 'same'|'add'|'remove', 'content' => string].
 */
function line_diff(string $old, string $new): array
{
    $oldLines = explode("\n", $old);
    $newLines = explode("\n", $new);

    // Simple LCS-based diff
    $m = count($oldLines);
    $n = count($newLines);
    $dp = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));

    for ($i = 1; $i <= $m; $i++) {
        for ($j = 1; $j <= $n; $j++) {
            if ($oldLines[$i - 1] === $newLines[$j - 1]) {
                $dp[$i][$j] = $dp[$i - 1][$j - 1] + 1;
            } else {
                $dp[$i][$j] = max($dp[$i - 1][$j], $dp[$i][$j - 1]);
            }
        }
    }

    $result = [];
    $i = $m;
    $j = $n;
    $stack = [];

    while ($i > 0 || $j > 0) {
        if ($i > 0 && $j > 0 && $oldLines[$i - 1] === $newLines[$j - 1]) {
            $stack[] = ['type' => 'same', 'content' => $oldLines[$i - 1]];
            $i--;
            $j--;
        } elseif ($j > 0 && ($i === 0 || $dp[$i][$j - 1] >= $dp[$i - 1][$j])) {
            $stack[] = ['type' => 'add', 'content' => $newLines[$j - 1]];
            $j--;
        } else {
            $stack[] = ['type' => 'remove', 'content' => $oldLines[$i - 1]];
            $i--;
        }
    }

    return array_reverse($stack);
}

function api_pages_revision_diff(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.read');

    $revisionId = (string) request_param('revision_id', '');
    $compareTo = (string) request_param('compare_to', '');

    if ($revisionId === '') {
        json_response(['error' => 'revision_id required'], 422);
    }

    $revision = fetch_revision($revisionId);

    if ($revision === null) {
        json_response(['error' => 'revision not found'], 404);
    }

    $page = fetch_page((int) $revision['page_id']);

    if ($compareTo === '') {
        // Compare against current revision
        if ($page === null) {
            json_response(['error' => 'page not found'], 404);
        }
        $compareRevision = fetch_revision((string) ($page['current_revision_id'] ?? ''));
    } else {
        $compareRevision = fetch_revision($compareTo);
    }

    if ($compareRevision === null) {
        json_response(['error' => 'compare_to revision not found'], 404);
    }

    // Diff title and content (exclude created_at/committed_at which are always different)
    $titleDiff = line_diff($compareRevision['title'], $revision['title']);
    $contentDiff = line_diff($compareRevision['content_md'], $revision['content_md']);

    json_response([
        'title' => $titleDiff,
        'content_md' => $contentDiff,
    ]);
}

function api_pages_revision_restore(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');

    $body = read_json_body();
    $revisionId = (string) ($body['revision_id'] ?? '');

    if ($revisionId === '') {
        json_response(['error' => 'revision_id required'], 422);
    }

    $revision = fetch_revision($revisionId);

    if ($revision === null) {
        json_response(['error' => 'revision not found'], 404);
    }

    $page = fetch_page((int) $revision['page_id']);

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    /*
     * Restore content only. Publish state and hide-from-search are page-level
     * flags, so a content restore deliberately leaves them untouched.
     */
    $now = date('Y-m-d H:i:s');
    $user = current_user();

    db()->prepare(
        'UPDATE pages SET slug = ?, title = ?, content_md = ?,
               created_at = ?, updated_at = ?, updated_by = ?, current_revision_id = ?
         WHERE id = ?'
    )->execute([
        $revision['slug'],
        $revision['title'],
        $revision['content_md'],
        $revision['created_at'],
        $now,
        $user['id'],
        $revision['revision_id'],
        $page['id'],
    ]);

    json_response(['page' => page_payload(fetch_page($page['id']))]);
}

function api_pages_grants(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');

    $page = fetch_page((int) request_param('page_id', '0'));

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    $user = require_auth();

    if (!is_admin($user) && (int) $page['created_by'] !== (int) $user['id']) {
        json_response(['error' => 'forbidden'], 403);
    }

    $stmt = db()->prepare(
        'SELECT u.username, u.name, gu.name AS granted_by_name, g.created_at, g.permission, g.note
           FROM page_grants g
           JOIN users u ON u.id = g.user_id
           LEFT JOIN users gu ON gu.id = g.granted_by
          WHERE g.page_id = ?
          ORDER BY u.username'
    );
    $stmt->execute([$page['id']]);
    $grantRows = $stmt->fetchAll();

    /*
     * The effective access list always includes the page owner and every
     * admin (they can edit by policy, with or without an explicit grant).
     * Explicit grants are appended; users already listed are skipped.
     */
    $items = [];
    $seen = [];

    if ($page['created_by'] !== null) {
        $stmt = db()->prepare('SELECT username, name FROM users WHERE id = ?');
        $stmt->execute([(int) $page['created_by']]);
        $owner = $stmt->fetch();

        if ($owner !== false) {
            $items[] = [
                'username' => $owner['username'],
                'name' => $owner['name'],
                'granted_by_name' => null,
                'created_at' => null,
                'permission' => 'edit',
                'note' => null,
                'kind' => 'owner',
            ];
            $seen[$owner['username']] = true;
        }
    }

    $admins = db()->query(
        'SELECT DISTINCT u.username, u.name
           FROM users u
           JOIN user_roles ur ON ur.user_id = u.id
           JOIN roles r ON r.id = ur.role_id
          WHERE r.code = \'admin\' AND u.is_active = 1
          ORDER BY u.username'
    )->fetchAll();

    foreach ($admins as $admin) {
        if (isset($seen[$admin['username']])) {
            continue;
        }
        $items[] = [
            'username' => $admin['username'],
            'name' => $admin['name'],
            'granted_by_name' => null,
            'created_at' => null,
            'permission' => 'edit',
            'note' => null,
            'kind' => 'admin',
        ];
        $seen[$admin['username']] = true;
    }

    foreach ($grantRows as $grant) {
        if (isset($seen[$grant['username']])) {
            continue;
        }
        $items[] = [
            'username' => $grant['username'],
            'name' => $grant['name'],
            'granted_by_name' => (string) $grant['granted_by_name'],
            'created_at' => $grant['created_at'],
            'permission' => $grant['permission'],
            'note' => $grant['note'] !== null && $grant['note'] !== '' ? $grant['note'] : null,
            'kind' => 'grant',
        ];
    }

    usort(
        $items,
        static fn (array $a, array $b): int => strcasecmp($a['username'], $b['username'])
    );

    json_response(['grants' => $items]);
}

function api_pages_grant(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');

    $body = read_json_body();
    $page = fetch_page((int) ($body['page_id'] ?? 0));

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    $user = require_auth();

    if (!is_admin($user) && (int) $page['created_by'] !== (int) $user['id']) {
        json_response(['error' => 'forbidden'], 403);
    }

    $username = trim((string) ($body['username'] ?? ''));

    if ($username === '') {
        json_response(['error' => 'username is required'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM users WHERE username = ? AND is_active = 1');
    $stmt->execute([$username]);
    $targetId = $stmt->fetchColumn();

    if ($targetId === false) {
        json_response(['error' => 'user not found'], 404);
    }

    $permission = (string) ($body['permission'] ?? 'edit');

    if (!in_array($permission, ['edit', 'view'], true)) {
        json_response(['error' => 'permission must be edit or view'], 422);
    }

    $note = array_key_exists('note', $body) && $body['note'] !== null
        ? trim((string) $body['note'])
        : null;

    if ($note !== null && mb_strlen($note) > 200) {
        json_response(['error' => 'note is too long (max 200 characters)'], 422);
    }

    if ($permission === 'edit' && $username !== '_guest_' && !can((int) $targetId, 'pages.write')) {
        json_response(['error' => 'user lacks pages.write permission'], 422);
    }

    /*
     * Upsert: granting again with a different permission updates the
     * existing grant (used by the editor's edit/view toggle). The note is
     * only touched when the client sends it, so a permission-only change
     * keeps the existing note.
     */
    $stmt = db()->prepare(
        'INSERT INTO page_grants (page_id, user_id, granted_by, permission, note)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(page_id, user_id)
         DO UPDATE SET granted_by = excluded.granted_by, permission = excluded.permission,
                       note = COALESCE(excluded.note, page_grants.note)'
    );
    $stmt->execute([$page['id'], (int) $targetId, $user['id'], $permission, $note]);

    json_response(['ok' => true]);
}

function api_pages_revoke_grant(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');

    $body = read_json_body();
    $page = fetch_page((int) ($body['page_id'] ?? 0));

    if ($page === null) {
        json_response(['error' => 'page not found'], 404);
    }

    $user = require_auth();

    if (!is_admin($user) && (int) $page['created_by'] !== (int) $user['id']) {
        json_response(['error' => 'forbidden'], 403);
    }

    $username = trim((string) ($body['username'] ?? ''));

    if ($username === '') {
        json_response(['error' => 'username is required'], 422);
    }

    if ($username === '_guest_') {
        json_response(['error' => 'the guest grant cannot be removed'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $targetId = $stmt->fetchColumn();

    if ($targetId === false) {
        json_response(['error' => 'user not found'], 404);
    }

    $stmt = db()->prepare('DELETE FROM page_grants WHERE page_id = ? AND user_id = ?');
    $stmt->execute([$page['id'], (int) $targetId]);

    json_response(['ok' => true]);
}

function api_users_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('users.manage');

    $users = db()->query(
        'SELECT id, username, email, name, is_active, must_change_password, created_at, updated_at
           FROM users WHERE username <> \'_guest_\' ORDER BY id'
    )->fetchAll();

    $roles = db()->query(
        'SELECT ur.user_id, r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id'
    )->fetchAll();

    $byUser = [];

    foreach ($roles as $row) {
        $byUser[$row['user_id']][] = $row['code'];
    }

    $direct = db()->query(
        'SELECT up.user_id, p.code
           FROM user_permissions up JOIN permissions p ON p.id = up.permission_id
          ORDER BY p.code'
    )->fetchAll();

    $permissionsByUser = [];

    foreach ($direct as $row) {
        $permissionsByUser[$row['user_id']][] = $row['code'];
    }

    foreach ($users as &$row) {
        $row['roles'] = $byUser[$row['id']] ?? [];
        // Direct grants only; the effective set also includes role permissions.
        $row['permissions'] = $permissionsByUser[$row['id']] ?? [];
    }
    unset($row);

    json_response(['users' => $users]);
}

function api_users_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('users.manage');

    $body = read_json_body();
    $username = trim((string) ($body['username'] ?? ''));
    $password = (string) ($body['password'] ?? '');
    $name = trim((string) ($body['name'] ?? $username));
    $email = isset($body['email']) && $body['email'] !== '' ? trim((string) $body['email']) : null;
    $roleIds = array_values(array_unique(array_map('intval', (array) ($body['role_ids'] ?? []))));

    $errors = [];

    $usernameErrors = validate_username($username);
    if ($usernameErrors !== []) {
        $errors['username'] = $usernameErrors;
    }

    if ($username === '_guest_') {
        $errors['username'] = ['reserved username'];
    }

    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = ['invalid email'];
    }

    if ($username !== '_guest_' && username_in_use_as_email($username, 0)) {
        $errors['username'] = ['already used as an email'];
    }

    if ($email !== null && email_in_use($email, 0)) {
        $errors['email'] = ['already in use'];
    }

    $passwordErrors = validate_password($password);
    if ($passwordErrors !== []) {
        $errors['password'] = $passwordErrors;
    }

    if ($roleIds !== [] && count($roleIds) !== countRoleIds($roleIds)) {
        $errors['role_ids'] = ['unknown role'];
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    $stmt = db()->prepare('SELECT 1 FROM users WHERE username = ?');
    $stmt->execute([$username]);
    if ($stmt->fetch() !== false) {
        json_response(['error' => 'username already exists'], 409);
    }

    if ($email !== null) {
        $stmt = db()->prepare('SELECT 1 FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch() !== false) {
            json_response(['error' => 'email already exists'], 409);
        }
    }

    $stmt = db()->prepare(
        'INSERT INTO users (username, email, name, password_hash) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$username, $email, $name, password_hash($password, PASSWORD_DEFAULT)]);
    $userId = (int) db()->lastInsertId();

    assign_roles($userId, $roleIds);

    json_response(['user' => user_payload($userId)], 201);
}

function api_users_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('users.manage');

    $body = read_json_body();
    $id = (int) ($body['id'] ?? request_param('id', '0'));

    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    if ($row === false) {
        json_response(['error' => 'user not found'], 404);
    }

    $sets = [];
    $params = [];
    $errors = [];
    $passwordChanged = false;
    $deactivated = false;

    if (array_key_exists('name', $body)) {
        $sets[] = 'name = :name';
        $params['name'] = trim((string) $body['name']);
    }

    if (array_key_exists('email', $body)) {
        $email = $body['email'] === '' || $body['email'] === null
            ? null
            : trim((string) $body['email']);

        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = ['invalid email'];
        } elseif (email_in_use($email, $id)) {
            $errors['email'] = ['already in use'];
        } else {
            $sets[] = 'email = :email';
            $params['email'] = $email;
        }
    }

    if (array_key_exists('password', $body) && $body['password'] !== '') {
        $passwordErrors = validate_password((string) $body['password']);
        if ($passwordErrors !== []) {
            $errors['password'] = $passwordErrors;
        } else {
            $sets[] = 'password_hash = :password';
            $params['password'] = password_hash((string) $body['password'], PASSWORD_DEFAULT);
            $passwordChanged = true;
        }
    }

    if (array_key_exists('is_active', $body)) {
        $sets[] = 'is_active = :is_active';
        $params['is_active'] = (int) (bool) $body['is_active'];
        $deactivated = $params['is_active'] === 0;
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    if ($sets !== []) {
        $sets[] = 'updated_at = datetime(\'now\')';
        $params['id'] = $id;
        db()->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id')
            ->execute($params);
    }

    /*
     * An admin-set password must not leave the old sessions alive: revoke them
     * all, including the admin's own if they just reset their own account.
     */
    if ($passwordChanged) {
        revoke_sessions($id);
    }

    /* Deactivation already blocks the session in lookup_session(); drop the rows. */
    if ($deactivated) {
        revoke_sessions($id);
    }

    json_response(['user' => user_payload($id)]);
}

function api_users_set_roles(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('roles.manage');

    $body = read_json_body();
    $id = (int) ($body['id'] ?? 0);
    $roleIds = array_values(array_unique(array_map('intval', (array) ($body['role_ids'] ?? []))));

    $stmt = db()->prepare('SELECT 1 FROM users WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->fetch() === false) {
        json_response(['error' => 'user not found'], 404);
    }

    if ($roleIds !== [] && count($roleIds) !== countRoleIds($roleIds)) {
        json_response(['error' => 'unknown role'], 422);
    }

    assign_roles($id, $roleIds);

    json_response(['user' => user_payload($id)]);
}

function api_users_set_permissions(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('users.manage');

    $body = read_json_body();
    $id = (int) ($body['id'] ?? 0);
    $codes = array_values(array_unique(array_filter(
        array_map(
            static fn ($code): string => is_string($code) ? trim($code) : '',
            (array) ($body['permissions'] ?? [])
        ),
        static fn (string $code): bool => $code !== ''
    )));

    $stmt = db()->prepare('SELECT 1 FROM users WHERE id = ?');
    $stmt->execute([$id]);

    if ($stmt->fetch() === false) {
        json_response(['error' => 'user not found'], 404);
    }

    $permissionIds = [];

    if ($codes !== []) {
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $stmt = db()->prepare("SELECT id, code FROM permissions WHERE code IN ($placeholders)");
        $stmt->execute($codes);

        $found = [];

        foreach ($stmt->fetchAll() as $row) {
            $permissionIds[] = (int) $row['id'];
            $found[] = $row['code'];
        }

        if (count($found) !== count($codes)) {
            json_response(['error' => 'unknown permission'], 422);
        }
    }

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pdo->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$id]);

        $insert = $pdo->prepare(
            'INSERT OR IGNORE INTO user_permissions (user_id, permission_id) VALUES (?, ?)'
        );

        foreach ($permissionIds as $permissionId) {
            $insert->execute([$id, $permissionId]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    json_response(['user' => user_payload($id)]);
}

function api_roles_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('roles.manage');

    $roles = db()->query('SELECT id, code, name, description FROM roles ORDER BY id')->fetchAll();

    $links = db()->query(
        'SELECT rp.role_id, p.code
           FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
          ORDER BY p.code'
    )->fetchAll();

    $byRole = [];

    foreach ($links as $row) {
        $byRole[$row['role_id']][] = $row['code'];
    }

    foreach ($roles as &$row) {
        $row['permissions'] = $byRole[$row['id']] ?? [];
    }
    unset($row);

    json_response(['roles' => $roles]);
}

/**
 * All tags across every page, with usage counts, sorted by count
 * (descending) then name. Tags are read from each page's front matter.
 */
function api_tags_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $view = view_filter_sql();
    $whereParts = [];

    if ($view['clause'] !== '') {
        $whereParts[] = $view['clause'];
    }

    if (!api_include_hidden_param()) {
        $whereParts[] = 'p.hide_from_search = 0';
    }

    $where = $whereParts === [] ? '' : 'WHERE ' . implode(' AND ', $whereParts);
    $stmt = db()->prepare('SELECT content_md FROM pages p ' . $where);
    $stmt->execute($view['params']);

    $counts = [];

    foreach ($stmt->fetchAll() as $row) {
        foreach (front_matter_tags($row['content_md']) as $tag) {
            $counts[$tag] = ($counts[$tag] ?? 0) + 1;
        }
    }

    $tags = [];

    foreach ($counts as $name => $count) {
        $tags[] = ['name' => $name, 'count' => $count];
    }

    usort(
        $tags,
        static fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]
    );

    json_response(['tags' => $tags]);
}

/* ------------------------------------------------------------------ */
/* Assets                                                             */
/* ------------------------------------------------------------------ */

/**
 * SQL clause (with named params) restricting an assets query to rows the
 * current user may see: public rows, plus rows they uploaded or hold a grant
 * on. Admins see everything.
 */
function asset_view_filter_sql(): array
{
    $user = current_user();

    if ($user !== null && is_admin($user)) {
        return ['clause' => '', 'params' => []];
    }

    $uid = $user !== null ? (int) $user['id'] : -1;

    return [
        'clause' => '(a.is_public = 1 OR a.uploaded_by = :vf_uid OR EXISTS ('
            . 'SELECT 1 FROM asset_grants g WHERE g.asset_id = a.id AND g.user_id = :vf_uid2))',
        'params' => ['vf_uid' => $uid, 'vf_uid2' => $uid],
    ];
}

function api_assets_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_auth();

    $kind = request_param('kind');

    if ($kind !== null && !in_array($kind, ['image', 'video'], true)) {
        json_response(['error' => 'invalid kind'], 422);
    }

    $q = request_param('q');
    $page = max(1, (int) request_param('page', '1'));
    $perPage = min(100, max(1, (int) request_param('per_page', '20')));

    $where = [];
    $params = [];

    $view = asset_view_filter_sql();

    if ($view['clause'] !== '') {
        $where[] = $view['clause'];
        $params = array_merge($params, $view['params']);
    }

    if ($kind !== null) {
        $where[] = 'a.kind = :kind';
        $params['kind'] = $kind;
    }

    if ($q !== null && trim($q) !== '') {
        $where[] = 'a.name LIKE :q';
        $params['q'] = '%' . trim($q) . '%';
    }

    $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

    $stmt = db()->prepare('SELECT COUNT(*) FROM assets a ' . $whereSql);
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    $sql = 'SELECT a.*, u.name AS uploaded_by_name
              FROM assets a
              LEFT JOIN users u ON u.id = a.uploaded_by
              ' . $whereSql . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT :limit OFFSET :offset';

    $stmt = db()->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map('asset_payload', $stmt->fetchAll());

    json_response([
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
    ]);
}

function api_assets_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();

    $row = fetch_asset_meta((int) request_param('id', '0'));

    if ($row === null || !can_view_asset($user, $row)) {
        json_response(['error' => 'asset not found'], 404);
    }

    json_response(['asset' => asset_payload($row)]);
}

function api_assets_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('assets.upload');

    /*
     * Reject oversized requests up front from the declared length when
     * PHP has not already capped them (post_max_size truncates before
     * any app code runs, so this is defense-in-depth for honest clients).
     */
    $declared = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

    if ($declared > 0 && $declared > asset_effective_cap('video') + 1024 * 1024) {
        json_response([
            'error' => 'file too large',
            'max_bytes' => asset_effective_cap('video'),
        ], 413);
    }

    if (!isset($_FILES['file']) || $_FILES['file']['error'] === UPLOAD_ERR_NO_FILE) {
        json_response(['error' => 'file is required'], 422);
    }

    $file = $_FILES['file'];

    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        json_response([
            'error' => 'file too large',
            'max_bytes' => asset_php_upload_limit(),
            'reason' => 'php_upload_limit',
        ], 413);
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_response(['error' => 'upload failed'], 400);
    }

    $size = (int) filesize($file['tmp_name']);

    /*
     * MIME is sniffed from magic bytes, never trusted from the client.
     * The client-declared type is only a tie-breaker when fileinfo is
     * unavailable.
     */
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo !== false ? (string) finfo_file($finfo, $file['tmp_name']) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }
    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = (string) ($file['type'] ?? '');
    }

    $kind = asset_kind_for_mime($mime);

    if ($kind === null) {
        json_response(['error' => 'unsupported file type', 'mime' => $mime], 415);
    }

    $cap = asset_effective_cap($kind);

    if ($size > $cap) {
        json_response(['error' => 'file too large', 'max_bytes' => $cap], 413);
    }

    $name = trim((string) ($_POST['name'] ?? $file['name'] ?? ''));
    $name = (string) preg_replace('/[\x00-\x1F\/\\\\]/', '_', $name);
    $name = trim($name);

    if ($name === '') {
        $name = 'asset';
    }

    if (strlen($name) > ASSET_MAX_NAME_BYTES) {
        $name = substr($name, 0, ASSET_MAX_NAME_BYTES);
    }

    $width = isset($_POST['width']) && $_POST['width'] !== '' ? (int) $_POST['width'] : null;
    $height = isset($_POST['height']) && $_POST['height'] !== '' ? (int) $_POST['height'] : null;
    $duration = isset($_POST['duration']) && $_POST['duration'] !== '' ? (float) $_POST['duration'] : null;

    if ($width !== null && $width <= 0) {
        $width = null;
    }
    if ($height !== null && $height <= 0) {
        $height = null;
    }
    if ($duration !== null && $duration <= 0) {
        $duration = null;
    }

    /*
     * Content-addressed dedupe: an identical file returns the existing
     * row instead of inserting a duplicate.
     */
    $md5 = md5_file($file['tmp_name']);
    $stmt = db()->prepare('SELECT id FROM assets WHERE md5 = ?');
    $stmt->execute([$md5]);
    $existingId = $stmt->fetchColumn();

    if ($existingId !== false) {
        json_response([
            'asset' => asset_payload(fetch_asset_meta((int) $existingId)),
            'duplicate' => true,
        ], 200);
    }

    /*
     * The optional thumbnail (generated client-side) is stored beside the
     * original. It is tiny (<= ASSET_THUMB_MAX_BYTES), so buffering it is
     * fine; both it and the original go through the storage backend, never
     * into the database.
     */
    $thumbKey = null;
    $thumbMime = null;

    if (isset($_FILES['thumb']) && $_FILES['thumb']['error'] === UPLOAD_ERR_OK) {
        $thumbSize = (int) filesize($_FILES['thumb']['tmp_name']);

        if ($thumbSize > 0 && $thumbSize <= ASSET_THUMB_MAX_BYTES) {
            $thumbMime = (string) ($_FILES['thumb']['type'] ?? '');

            if ($thumbMime === '' || !str_starts_with($thumbMime, 'image/')) {
                $tfinfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($tfinfo !== false) {
                    $thumbMime = (string) finfo_file($tfinfo, $_FILES['thumb']['tmp_name']);
                    finfo_close($tfinfo);
                }
            }

            if (!str_starts_with($thumbMime, 'image/')) {
                $thumbMime = 'image/webp';
            }

            [, $thumbKey] = asset_store_file((string) $_FILES['thumb']['tmp_name'], $thumbMime);
        }
    }

    $user = current_user();

    /*
     * Store the original first: the row is only written once the bytes are on
     * disk, so a failed write leaves no row pointing at a missing object. A
     * rollback here removes the orphaned object (see assets.gc).
     */
    try {
        [$storage, $storageKey, $etag] = asset_store_file((string) $file['tmp_name'], $mime);
    } catch (Throwable $e) {
        if ($thumbKey !== null) {
            asset_storage()->delete((string) $thumbKey);
        }

        error_log('sifpress: asset storage failed: ' . $e->getMessage());

        json_response(['error' => 'could not store the uploaded file'], 500);
    }

    /*
     * Build the INSERT from the columns this database actually has: `data` and
     * `thumb` are dropped once every asset lives in storage (phase 5 of
     * docs/asset-storage-plan.md). New rows never fill them anyway, so they are
     * written as NULL while they exist.
     */
    $stmt = db()->prepare(asset_insert_sql());
    $stmt->bindValue(1, $name);
    $stmt->bindValue(2, $mime);
    $stmt->bindValue(3, $kind);
    $stmt->bindValue(4, $size, PDO::PARAM_INT);
    $stmt->bindValue(5, $width, PDO::PARAM_INT);
    $stmt->bindValue(6, $height, PDO::PARAM_INT);
    $stmt->bindValue(7, $duration);
    $stmt->bindValue(8, $md5);
    /* The legacy columns are literal NULLs, so they take no parameter: the
     * first one after md5 is number 9 either way. */
    $at = 9;
    $stmt->bindValue($at, $thumbMime);
    $stmt->bindValue($at + 1, $user['id'], PDO::PARAM_INT);
    $stmt->bindValue($at + 2, $storage);
    $stmt->bindValue($at + 3, $storageKey);
    $stmt->bindValue($at + 4, $thumbKey);
    $stmt->bindValue($at + 5, $etag);
    $stmt->execute();

    $id = (int) db()->lastInsertId();

    json_response(['asset' => asset_payload(fetch_asset_meta($id))], 201);
}

function api_assets_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_auth();

    $body = read_json_body();
    $row = fetch_asset_meta((int) ($body['id'] ?? request_param('id', '0')));

    if ($row === null) {
        json_response(['error' => 'asset not found'], 404);
    }

    $user = current_user();

    if (!can_edit_asset($user, $row)) {
        json_response(['error' => 'forbidden'], 403);
    }

    $sets = [];
    $params = [];
    $errors = [];

    if (array_key_exists('name', $body)) {
        $name = trim((string) $body['name']);

        if ($name === '') {
            $errors['name'] = ['required'];
        } elseif (strlen($name) > ASSET_MAX_NAME_BYTES) {
            $errors['name'] = ['must be at most ' . ASSET_MAX_NAME_BYTES . ' characters'];
        } else {
            $sets[] = 'name = :name';
            $params['name'] = $name;
        }
    }

    if (array_key_exists('is_public', $body)) {
        $sets[] = 'is_public = :is_public';
        $params['is_public'] = (int) (bool) $body['is_public'];
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    if ($sets !== []) {
        $params['id'] = (int) $row['id'];
        db()->prepare('UPDATE assets SET ' . implode(', ', $sets) . ' WHERE id = :id')
            ->execute($params);
    }

    json_response(['asset' => asset_payload(fetch_asset_meta((int) $row['id']))]);
}

/* ------------------------------------------------------------------ */
/* Chunked / resumable upload                                         */
/* ------------------------------------------------------------------ */

/** Upload row + client-facing helpers. */
function asset_upload_row(string $token): ?array
{
    $stmt = db()->prepare('SELECT * FROM asset_uploads WHERE token = ?');
    $stmt->execute([$token]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * An upload may be driven by the user who started it, or by an admin (who can
 * see everything). A uuid in the URL is never authorization on its own.
 */
function asset_upload_claim(array $row, array $user): void
{
    if ((int) $row['user_id'] === (int) $user['id'] || is_admin($user)) {
        return;
    }

    json_response(['error' => 'forbidden'], 403);
}

function asset_upload_parts(array $row): array
{
    $decoded = json_decode((string) $row['parts_json'], true);

    return is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
}

/** Total part count for a file of $size bytes at $partSize per part. */
function asset_upload_part_count(int $size, int $partSize): int
{
    return $size <= 0 ? 0 : (int) ceil($size / $partSize);
}

/**
 * `assets.upload.create` — reserve an upload and hand the client everything it
 * needs to send the body: the part size the server can accept, and the parts
 * that already landed (which is what makes a resumed upload cheap).
 */
function api_assets_upload_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();

    require_permission('assets.upload');

    $body = read_json_body();
    $name = trim((string) ($body['name'] ?? ''));
    $size = (int) ($body['size_bytes'] ?? 0);
    $errors = [];

    if ($name === '') {
        $errors['name'] = ['required'];
    } elseif (strlen($name) > ASSET_MAX_NAME_BYTES) {
        $errors['name'] = ['must be at most ' . ASSET_MAX_NAME_BYTES . ' characters'];
    }

    if ($size <= 0) {
        $errors['size_bytes'] = ['must be a positive integer'];
    } elseif ($size > asset_effective_cap('video', true)) {
        /*
         * The kind is only known once the bytes are here (MIME is sniffed at
         * complete), so this is the most permissive cap; complete() re-checks
         * against the kind it actually detects. Note this ignores the php.ini
         * upload limits: no single request carries more than one part, which is
         * what chunked upload is for.
         */
        $errors['size_bytes'] = [
            'must be at most ' . asset_effective_cap('video', true) . ' bytes',
        ];
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    $name = (string) preg_replace('/[\x00-\x1F\/\\\\]/', '_', $name);

    /*
     * Resume: the client remembers the upload id and sends it back. Reattach
     * to that reservation when it still belongs to this user, has not expired
     * and describes the same file — the answer is the part list, so only the
     * missing bytes travel. Anything that does not line up starts fresh rather
     * than resuming into someone else's or a different file's staging area.
     */
    $resume = trim((string) ($body['upload_id'] ?? ''));

    if ($resume !== '') {
        $existing = asset_upload_row($resume);

        if (
            $existing !== null
            && (int) $existing['user_id'] === (int) $user['id']
            && (int) $existing['size_bytes'] === $size
            && (string) $existing['name'] === $name
            && (string) $existing['expires_at'] > gmdate('Y-m-d H:i:s')
        ) {
            $path = asset_staging_path($resume);

            if ($path !== null && is_file($path)) {
                json_response([
                    'upload_id' => $resume,
                    'part_size' => (int) $existing['part_size'],
                    'parts_total' => asset_upload_part_count($size, (int) $existing['part_size']),
                    'parts' => asset_upload_parts($existing),
                    'expires_at' => (string) $existing['expires_at'],
                    'resumed' => true,
                ]);
            }
        }
    }

    /* Opportunistic sweep of anything abandoned before the last day. */
    try {
        asset_upload_purge_expired();
    } catch (Throwable $e) {
        error_log('sifpress: upload sweep failed: ' . $e->getMessage());
    }

    $token = asset_uuid_v4();
    $partSize = asset_upload_part_size();

    $stmt = db()->prepare(
        'INSERT INTO asset_uploads (token, name, mime, size_bytes, part_size, width, height, duration, user_id, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, datetime(\'now\', ?))'
    );
    $stmt->execute([
        $token,
        $name !== '' ? $name : 'asset',
        isset($body['mime']) ? substr((string) $body['mime'], 0, 128) : null,
        $size,
        $partSize,
        isset($body['width']) && (int) $body['width'] > 0 ? (int) $body['width'] : null,
        isset($body['height']) && (int) $body['height'] > 0 ? (int) $body['height'] : null,
        isset($body['duration']) && (float) $body['duration'] > 0 ? (float) $body['duration'] : null,
        $user['id'],
        '+' . asset_upload_ttl() . ' seconds',
    ]);

    asset_staging_dir_ready();

    json_response([
        'upload_id' => $token,
        'part_size' => $partSize,
        'parts_total' => asset_upload_part_count($size, $partSize),
        'parts' => [],
        'expires_at' => gmdate('Y-m-d H:i:s', time() + asset_upload_ttl()),
    ], 201);
}

/**
 * `assets.upload.part` — one chunk as a raw `application/octet-stream` body.
 *
 * The offset is derived from the part index rather than trusted from the
 * client, and the length is checked against both the part size and the
 * declared file size, so a client cannot write outside its own upload.
 */
function api_assets_upload_part(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();

    require_permission('assets.upload');

    $token = trim((string) request_param('upload_id', ''));
    $row = asset_upload_row($token);

    if ($row === null) {
        json_response(['error' => 'upload not found'], 404);
    }

    asset_upload_claim($row, $user);

    $part = (int) request_param('part', '-1');

    if ($part < 0 || $part >= asset_upload_part_count((int) $row['size_bytes'], (int) $row['part_size'])) {
        json_response(['error' => 'part out of range'], 422);
    }

    $partSize = (int) $row['part_size'];
    $size = (int) $row['size_bytes'];
    $offset = $part * $partSize;
    $expected = min($partSize, $size - $offset);

    $body = file_get_contents('php://input');

    if ($body === false || $body === '') {
        json_response(['error' => 'empty part'], 422);
    }

    if (strlen($body) !== $expected) {
        json_response([
            'error' => 'part has the wrong length',
            'expected_bytes' => $expected,
            'received_bytes' => strlen($body),
            'part_size' => $partSize,
        ], 422);
    }

    $path = asset_staging_path($token);

    if ($path === null) {
        json_response(['error' => 'upload not found'], 404);
    }

    asset_staging_dir_ready();

    /*
     * One writer at a time per upload: parts arrive concurrently, and without
     * the lock two of them could interleave writes inside the same file.
     */
    $handle = @fopen($path, 'c+b');

    if ($handle === false) {
        json_response(['error' => 'cannot open the staging file'], 500);
    }

    $written = 0;

    try {
        if (!flock($handle, LOCK_EX)) {
            json_response(['error' => 'cannot lock the staging file'], 500);
        }

        if (fseek($handle, $offset) !== 0) {
            json_response(['error' => 'cannot seek the staging file'], 500);
        }

        /* Write in chunks so a part never doubles the request in memory. */
        $remaining = $body;

        while ($remaining !== '') {
            $chunk = substr($remaining, 0, 1048576);
            $bytes = fwrite($handle, $chunk);

            if ($bytes === false || $bytes === 0) {
                json_response(['error' => 'cannot write the staging file'], 500);
            }

            $written += $bytes;
            $remaining = substr($remaining, $bytes);
        }

        fflush($handle);
    } finally {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }

    $parts = asset_upload_parts($row);

    if (!in_array($part, $parts, true)) {
        $parts[] = $part;
        sort($parts);

        db()->prepare('UPDATE asset_uploads SET parts_json = ? WHERE token = ?')
            ->execute([json_encode($parts), $token]);
    }

    clearstatcache(true, $path);

    json_response([
        'received' => $parts,
        'part' => $part,
        'bytes' => (int) @filesize($path),
        'staged_bytes' => $written,
    ]);
}

/**
 * `assets.upload.complete` — assemble, validate and store.
 *
 * multipart/form-data, because the (optional, client-generated) thumbnail
 * rides along with the fields. Validation is the same as the single-shot path:
 * MIME is sniffed from the assembled file's magic bytes, never taken from the
 * client, and the size is checked against the cap for the detected kind.
 */
function api_assets_upload_complete(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();

    require_permission('assets.upload');

    $token = trim((string) request_param('upload_id', ''));
    $row = asset_upload_row($token);

    if ($row === null) {
        json_response(['error' => 'upload not found'], 404);
    }

    asset_upload_claim($row, $user);

    $size = (int) $row['size_bytes'];
    $partCount = asset_upload_part_count($size, (int) $row['part_size']);
    $parts = asset_upload_parts($row);

    if (count($parts) !== $partCount) {
        json_response([
            'error' => 'upload is incomplete',
            'parts_received' => count($parts),
            'parts_total' => $partCount,
            'parts' => $parts,
        ], 409);
    }

    $path = asset_staging_path($token);

    if ($path === null || !is_file($path)) {
        json_response(['error' => 'staged file is gone'], 410);
    }

    clearstatcache(true, $path);

    if ((int) @filesize($path) !== $size) {
        json_response([
            'error' => 'staged file has the wrong size',
            'expected_bytes' => $size,
            'actual_bytes' => (int) @filesize($path),
        ], 422);
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo !== false ? (string) finfo_file($finfo, $path) : '';

    if ($finfo !== false) {
        finfo_close($finfo);
    }

    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = (string) ($_POST['mime'] ?? $row['mime'] ?? '');
    }

    $kind = asset_kind_for_mime($mime);

    if ($kind === null) {
        asset_upload_abandon($token);

        json_response(['error' => 'unsupported file type', 'mime' => $mime], 415);
    }

    $cap = asset_effective_cap($kind, true);

    if ($size > $cap) {
        asset_upload_abandon($token);

        json_response(['error' => 'file too large', 'max_bytes' => $cap, 'kind' => $kind], 413);
    }

    $md5 = md5_file($path);
    $claimed = trim((string) ($_POST['md5'] ?? ''));

    if ($claimed !== '' && !hash_equals(strtolower($claimed), $md5)) {
        json_response([
            'error' => 'checksum mismatch',
            'expected' => strtolower($claimed),
            'actual' => $md5,
        ], 422);
    }

    /* Content-addressed dedupe: an identical file returns the existing row. */
    $stmt = db()->prepare('SELECT id FROM assets WHERE md5 = ?');
    $stmt->execute([$md5]);
    $existingId = $stmt->fetchColumn();

    if ($existingId !== false) {
        asset_upload_abandon($token);

        json_response([
            'asset' => asset_payload(fetch_asset_meta((int) $existingId)),
            'duplicate' => true,
        ], 200);
    }

    /* Optional client-generated thumbnail, same rules as assets.create. */
    $thumbKey = null;
    $thumbMime = null;

    if (isset($_FILES['thumb']) && $_FILES['thumb']['error'] === UPLOAD_ERR_OK) {
        $thumbSize = (int) filesize($_FILES['thumb']['tmp_name']);

        if ($thumbSize > 0 && $thumbSize <= ASSET_THUMB_MAX_BYTES) {
            $thumbMime = (string) ($_FILES['thumb']['type'] ?? '');

            if ($thumbMime === '' || !str_starts_with($thumbMime, 'image/')) {
                $tfinfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($tfinfo !== false) {
                    $thumbMime = (string) finfo_file($tfinfo, $_FILES['thumb']['tmp_name']);
                    finfo_close($tfinfo);
                }
            }

            if (str_starts_with($thumbMime, 'image/')) {
                [, $thumbKey] = asset_store_file((string) $_FILES['thumb']['tmp_name'], $thumbMime);
            }
        }
    }

    try {
        [$storage, $storageKey, $etag] = asset_store_file($path, $mime);
    } catch (Throwable $e) {
        if ($thumbKey !== null) {
            asset_storage()->delete((string) $thumbKey);
        }

        error_log('sifpress: asset storage failed: ' . $e->getMessage());
        json_response(['error' => 'could not store the uploaded file'], 500);
    }

    /*
     * The row is written after the object exists. A failure here leaves an
     * orphan, which `assets gc` reclaims; the reverse order could not.
     */
    $stmt = db()->prepare(asset_insert_sql());
    $stmt->bindValue(1, (string) $row['name']);
    $stmt->bindValue(2, $mime);
    $stmt->bindValue(3, $kind);
    $stmt->bindValue(4, $size, PDO::PARAM_INT);
    $stmt->bindValue(5, $row['width'] !== null ? (int) $row['width'] : null, PDO::PARAM_INT);
    $stmt->bindValue(6, $row['height'] !== null ? (int) $row['height'] : null, PDO::PARAM_INT);
    $stmt->bindValue(7, $row['duration'] !== null ? (float) $row['duration'] : null);
    $stmt->bindValue(8, $md5);
    /* The legacy columns are literal NULLs, so they take no parameter: the
     * first one after md5 is number 9 either way. */
    $at = 9;
    $stmt->bindValue($at, $thumbMime);
    $stmt->bindValue($at + 1, $user['id'], PDO::PARAM_INT);
    $stmt->bindValue($at + 2, $storage);
    $stmt->bindValue($at + 3, $storageKey);
    $stmt->bindValue($at + 4, $thumbKey);
    $stmt->bindValue($at + 5, $etag);
    $stmt->execute();

    $id = (int) db()->lastInsertId();

    asset_upload_abandon($token);

    json_response(['asset' => asset_payload(fetch_asset_meta($id)), 'duplicate' => false], 201);
}

/** `assets.upload.cancel` — drop the reservation and its staged bytes. */
function api_assets_upload_cancel(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();

    require_permission('assets.upload');

    $token = trim((string) request_param('upload_id', ''));
    $row = asset_upload_row($token);

    if ($row === null) {
        json_response(['ok' => true]);
    }

    asset_upload_claim($row, $user);
    asset_upload_abandon($token);

    json_response(['ok' => true]);
}

/** Delete an upload's staging file and its row. */
function asset_upload_abandon(string $token): void
{
    $path = asset_staging_path($token);

    if ($path !== null && is_file($path)) {
        @unlink($path);
    }

    db()->prepare('DELETE FROM asset_uploads WHERE token = ?')->execute([$token]);
}

function api_assets_delete(string $method): never
{
    if ($method !== 'DELETE') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_auth();

    $row = fetch_asset_meta((int) request_param('id', '0'));

    if ($row === null) {
        json_response(['error' => 'asset not found'], 404);
    }

    $user = current_user();

    if (!can_edit_asset($user, $row)) {
        json_response(['error' => 'forbidden'], 403);
    }

    /*
     * The row goes first: the bytes are only reachable through it (the asset
     * directory lives outside the docroot), so removing the row makes any
     * leftover object unreachable, and `assets gc` reclaims it. Doing it in
     * this order means a storage failure can never leave a row whose object
     * has already vanished.
     */
    db()->prepare('DELETE FROM assets WHERE id = ?')->execute([(int) $row['id']]);

    foreach ([(string) ($row['storage_key'] ?? ''), (string) ($row['thumb_key'] ?? '')] as $key) {
        if ($key !== '') {
            try {
                asset_storage()->delete($key);
            } catch (Throwable $e) {
                error_log('sifpress: could not delete asset object: ' . $e->getMessage());
            }
        }
    }

    json_response(['ok' => true]);
}

/* ------------------------------------------------------------------ */
/* Asset grants                                                       */
/* ------------------------------------------------------------------ */

function api_assets_grants(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();
    $asset = fetch_asset_meta((int) request_param('asset_id', '0'));

    if ($asset === null || !can_view_asset($user, $asset)) {
        json_response(['error' => 'asset not found'], 404);
    }

    $stmt = db()->prepare(
        'SELECT u.username, u.name, gu.name AS granted_by_name, g.created_at
           FROM asset_grants g
           JOIN users u ON u.id = g.user_id
           LEFT JOIN users gu ON gu.id = g.granted_by
          WHERE g.asset_id = ?
          ORDER BY u.username'
    );
    $stmt->execute([(int) $asset['id']]);
    $grantRows = $stmt->fetchAll();

    /*
     * The effective editor list always includes the uploader and every admin
     * (they can edit by policy). Explicit grants are appended after them.
     */
    $items = [];
    $seen = [];

    if ($asset['uploaded_by'] !== null) {
        $stmt = db()->prepare('SELECT username, name FROM users WHERE id = ?');
        $stmt->execute([(int) $asset['uploaded_by']]);
        $owner = $stmt->fetch();

        if ($owner !== false) {
            $items[] = [
                'username' => $owner['username'],
                'name' => $owner['name'],
                'granted_by_name' => null,
                'created_at' => null,
                'kind' => 'owner',
            ];
            $seen[$owner['username']] = true;
        }
    }

    $admins = db()->query(
        'SELECT DISTINCT u.username, u.name
           FROM users u
           JOIN user_roles ur ON ur.user_id = u.id
           JOIN roles r ON r.id = ur.role_id
          WHERE r.code = \'admin\' AND u.is_active = 1
          ORDER BY u.username'
    )->fetchAll();

    foreach ($admins as $admin) {
        if (isset($seen[$admin['username']])) {
            continue;
        }
        $items[] = [
            'username' => $admin['username'],
            'name' => $admin['name'],
            'granted_by_name' => null,
            'created_at' => null,
            'kind' => 'admin',
        ];
        $seen[$admin['username']] = true;
    }

    foreach ($grantRows as $grant) {
        if (isset($seen[$grant['username']])) {
            continue;
        }
        $items[] = [
            'username' => $grant['username'],
            'name' => $grant['name'],
            'granted_by_name' => (string) $grant['granted_by_name'],
            'created_at' => $grant['created_at'],
            'kind' => 'grant',
        ];
    }

    usort(
        $items,
        static fn (array $a, array $b): int => strcasecmp($a['username'], $b['username'])
    );

    json_response(['grants' => $items]);
}

function api_assets_grant(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();
    $body = read_json_body();
    $asset = fetch_asset_meta((int) ($body['asset_id'] ?? 0));

    if ($asset === null || !can_view_asset($user, $asset)) {
        json_response(['error' => 'asset not found'], 404);
    }

    if (!can_edit_asset($user, $asset)) {
        json_response(['error' => 'forbidden'], 403);
    }

    $username = trim((string) ($body['username'] ?? ''));

    if ($username === '') {
        json_response(['error' => 'username is required'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM users WHERE username = ? AND is_active = 1');
    $stmt->execute([$username]);
    $targetId = $stmt->fetchColumn();

    if ($targetId === false) {
        json_response(['error' => 'user not found'], 404);
    }

    db()->prepare(
        'INSERT OR IGNORE INTO asset_grants (asset_id, user_id, granted_by) VALUES (?, ?, ?)'
    )->execute([(int) $asset['id'], (int) $targetId, (int) $user['id']]);

    json_response(['ok' => true]);
}

function api_assets_revoke_grant(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $user = require_auth();
    $body = read_json_body();
    $asset = fetch_asset_meta((int) ($body['asset_id'] ?? 0));

    if ($asset === null || !can_view_asset($user, $asset)) {
        json_response(['error' => 'asset not found'], 404);
    }

    if (!can_edit_asset($user, $asset)) {
        json_response(['error' => 'forbidden'], 403);
    }

    $username = trim((string) ($body['username'] ?? ''));

    if ($username === '') {
        json_response(['error' => 'username is required'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $targetId = $stmt->fetchColumn();

    if ($targetId === false) {
        json_response(['error' => 'user not found'], 404);
    }

    db()->prepare('DELETE FROM asset_grants WHERE asset_id = ? AND user_id = ?')
        ->execute([(int) $asset['id'], (int) $targetId]);

    json_response(['ok' => true]);
}

/* ------------------------------------------------------------------ */
/* Key-value store (KVs)                                              */
/* ------------------------------------------------------------------ */

const KV_MAX_KEY_LENGTH = 200;
const KV_MAX_VALUE_BYTES = 1024 * 1024;
const KV_BATCH_MAX_KEYS = 100;

function kv_fetch(string $key): ?array
{
    $stmt = db()->prepare(
        'SELECT k.*, cu.name AS created_by_name, uu.name AS updated_by_name
           FROM kv_pairs k
           LEFT JOIN users cu ON cu.id = k.created_by
           LEFT JOIN users uu ON uu.id = k.updated_by
          WHERE k.key = ?'
    );
    $stmt->execute([$key]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * SQL clause (with named params) restricting a kv_pairs query to rows the
 * current user may view: pairs they created, pairs carrying a grant for
 * them or for the _guest_ user (i.e. public). Admins see everything.
 */
function kv_view_filter_sql(): array
{
    $user = current_user();

    if ($user !== null && is_admin($user)) {
        return ['clause' => '', 'params' => []];
    }

    $uid = $user !== null ? (int) $user['id'] : -1;
    $guestId = guest_user_id();
    $ids = $guestId !== null ? [$guestId] : [];

    if ($uid > 0) {
        $ids[] = $uid;
    }

    $ids = array_values(array_unique($ids));
    $inParams = [];

    foreach ($ids as $i => $id) {
        $inParams[':kvf' . $i] = $id;
    }

    $placeholders = implode(',', array_keys($inParams));
    $clause = '(k.created_by = :kvfu OR EXISTS (
        SELECT 1 FROM kv_grants kg
         WHERE kg.kv_id = k.id AND kg.user_id IN (' . $placeholders . ')
    ))';

    return [
        'clause' => $clause,
        'params' => array_merge([':kvfu' => $uid], $inParams),
    ];
}

function kv_can_view(?array $user, array $row): bool
{
    if ($user !== null && is_admin($user)) {
        return true;
    }

    if ($user !== null
        && $row['created_by'] !== null
        && (int) $user['id'] === (int) $row['created_by']) {
        return true;
    }

    $guestId = guest_user_id();
    $ids = $guestId !== null ? [$guestId] : [];

    if ($user !== null) {
        $ids[] = (int) $user['id'];
    }

    $ids = array_values(array_unique($ids));

    if ($ids === []) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM kv_grants
          WHERE kv_id = ? AND user_id IN (' . $placeholders . ')'
    );
    $stmt->execute(array_merge([(int) $row['id']], $ids));

    return (int) $stmt->fetchColumn() > 0;
}

function kv_can_edit(array $user, array $row): bool
{
    if (is_admin($user)) {
        return true;
    }

    if ($row['created_by'] !== null && (int) $user['id'] === (int) $row['created_by']) {
        return true;
    }

    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM kv_grants
          WHERE kv_id = ? AND user_id = ? AND permission = 'edit'"
    );
    $stmt->execute([(int) $row['id'], (int) $user['id']]);

    return (int) $stmt->fetchColumn() > 0;
}

function kv_require_edit(array $row): void
{
    $user = require_auth();

    if (!kv_can_edit($user, $row)) {
        json_response([
            'error' => 'forbidden',
            'reason' => 'not the owner and no edit grant',
        ], 403);
    }
}

/**
 * Owner/admin gate for destructive and grant-management operations.
 */
function kv_require_owner_admin(array $row): void
{
    $user = require_auth();

    if (!is_admin($user)
        && ($row['created_by'] === null || (int) $row['created_by'] !== (int) $user['id'])) {
        json_response(['error' => 'forbidden'], 403);
    }
}

function kv_is_public(array $row): bool
{
    $guestId = guest_user_id();

    if ($guestId === null) {
        return false;
    }

    $stmt = db()->prepare('SELECT COUNT(*) FROM kv_grants WHERE kv_id = ? AND user_id = ?');
    $stmt->execute([(int) $row['id'], $guestId]);

    return (int) $stmt->fetchColumn() > 0;
}

function kv_payload(array $row): array
{
    $user = current_user();
    $schema = null;
    if ($row['schema_json'] !== null && $row['schema_json'] !== '') {
        $schema = json_decode($row['schema_json'], true);
    }

    return [
        'id' => (int) $row['id'],
        'key' => $row['key'],
        'value' => json_decode($row['value_json'], true),
        'schema' => $schema,
        'public' => kv_is_public($row),
        'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
        'created_by_name' => (string) ($row['created_by_name'] ?? ''),
        'updated_by' => $row['updated_by'] !== null ? (int) $row['updated_by'] : null,
        'updated_by_name' => (string) ($row['updated_by_name'] ?? ''),
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'],
        'can_edit' => $user !== null && kv_can_edit($user, $row),
    ];
}

function kv_grant_default_guest_view(int $kvId, int $grantedBy): void
{
    $guestId = guest_user_id();

    if ($guestId === null) {
        return;
    }

    db()->prepare(
        'INSERT OR IGNORE INTO kv_grants (kv_id, user_id, granted_by, permission)
         VALUES (?, ?, ?, ?)'
    )->execute([$kvId, $guestId, $grantedBy, 'view']);
}

/**
 * Encode the request body's `value` into a JSON string, appending a
 * `value` validation error when it is missing or not JSON-encodable.
 */
function kv_encode_value(array $body, array &$errors): string
{
    if (!array_key_exists('value', $body)) {
        $errors['value'] = ['required'];
        return '';
    }

    $json = json_encode($body['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($json === false) {
        $errors['value'] = ['must be valid JSON'];
        return '';
    }

    if (strlen($json) > KV_MAX_VALUE_BYTES) {
        $errors['value'] = ['too large (max ' . KV_MAX_VALUE_BYTES . ' bytes)'];
        return '';
    }

    return $json;
}

function api_kvs_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $q = request_param('q');
    $page = max(1, (int) request_param('page', '1'));
    $perPage = min(100, max(1, (int) request_param('per_page', '20')));

    $view = kv_view_filter_sql();
    $whereParts = [];
    $params = [];

    if ($q !== null && trim($q) !== '') {
        $whereParts[] = 'k.key LIKE :q';
        $params['q'] = '%' . trim($q) . '%';
    }

    if ($view['clause'] !== '') {
        $whereParts[] = $view['clause'];
    }

    $where = $whereParts === [] ? '' : 'WHERE ' . implode(' AND ', $whereParts);
    $params = array_merge($params, $view['params']);

    $stmt = db()->prepare('SELECT COUNT(*) FROM kv_pairs k ' . $where);
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    $sql = 'SELECT k.*, cu.name AS created_by_name, uu.name AS updated_by_name
              FROM kv_pairs k
              LEFT JOIN users cu ON cu.id = k.created_by
              LEFT JOIN users uu ON uu.id = k.updated_by
              ' . $where . '
             ORDER BY k.updated_at DESC, k.id DESC
             LIMIT :limit OFFSET :offset';

    $stmt = db()->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map('kv_payload', $stmt->fetchAll());

    json_response([
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
    ]);
}

function api_kvs_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $row = kv_fetch((string) request_param('key', ''));

    if ($row === null || !kv_can_view(current_user(), $row)) {
        json_response(['error' => 'kv pair not found'], 404);
    }

    json_response(['kv' => kv_payload($row)]);
}

function api_kvs_batch_get(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $body = read_json_body();
    $raw = $body['keys'] ?? null;

    if (!is_array($raw)) {
        json_response(
            ['error' => 'validation failed', 'errors' => ['keys' => ['must be an array']]],
            422,
        );
    }

    $seen = [];
    $keys = [];

    foreach ($raw as $entry) {
        if (!is_string($entry)) {
            json_response(
                ['error' => 'validation failed', 'errors' => ['keys' => ['must be an array of strings']]],
                422,
            );
        }

        $key = trim($entry);

        if ($key === '' || isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $keys[] = $key;
    }

    if (count($keys) > KV_BATCH_MAX_KEYS) {
        json_response(
            [
                'error' => 'validation failed',
                'errors' => ['keys' => ['too many keys (max ' . KV_BATCH_MAX_KEYS . ')']],
            ],
            422,
        );
    }

    $data = [];
    $notFound = $keys;

    if ($keys !== []) {
        $inParams = [];

        foreach ($keys as $i => $k) {
            $inParams[':k' . $i] = $k;
        }

        $placeholders = implode(',', array_keys($inParams));
        $stmt = db()->prepare('SELECT * FROM kv_pairs WHERE key IN (' . $placeholders . ')');
        $stmt->execute($inParams);
        $user = current_user();

        while ($row = $stmt->fetch()) {
            if (!kv_can_view($user, $row)) {
                continue;
            }

            $idx = array_search($row['key'], $keys, true);

            if ($idx !== false) {
                unset($notFound[$idx]);
            }

            $data[$row['key']] = json_decode($row['value_json'], true);
        }

        $notFound = array_values($notFound);
    }

    json_response(['data' => $data, 'not_found' => $notFound]);
}

function api_kvs_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('kvs.write');
    $user = current_user();
    $body = read_json_body();

    $key = trim((string) ($body['key'] ?? ''));
    $errors = [];

    if ($key === '') {
        $errors['key'] = ['required'];
    } elseif (mb_strlen($key) > KV_MAX_KEY_LENGTH) {
        $errors['key'] = ['must be at most ' . KV_MAX_KEY_LENGTH . ' characters'];
    }

    $json = kv_encode_value($body, $errors);

    $schemaJson = null;
    if (array_key_exists('schema', $body) && $body['schema'] !== null) {
        $schemaJson = json_encode($body['schema'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($schemaJson === false) {
            $errors['schema'] = ['must be valid JSON'];
        } elseif (strlen($schemaJson) > 65536) {
            $errors['schema'] = ['too large (max 64 KB)'];
        }
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    $stmt = db()->prepare('SELECT 1 FROM kv_pairs WHERE key = ?');
    $stmt->execute([$key]);
    if ($stmt->fetch() !== false) {
        json_response(['error' => 'key already exists'], 409);
    }

    $stmt = db()->prepare(
        'INSERT INTO kv_pairs (key, value_json, schema_json, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([$key, $json, $schemaJson, $user['id'], $user['id']]);

    $kvId = (int) db()->lastInsertId();
    kv_grant_default_guest_view($kvId, $user['id']);

    json_response(['kv' => kv_payload(kv_fetch($key))], 201);
}

function api_kvs_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $body = read_json_body();
    $row = kv_fetch((string) ($body['key'] ?? request_param('key', '')));

    if ($row === null) {
        json_response(['error' => 'kv pair not found'], 404);
    }

    kv_require_edit($row);

    $sets = [];
    $params = [];
    $errors = [];

    if (array_key_exists('new_key', $body)) {
        $newKey = trim((string) $body['new_key']);

        if ($newKey === '') {
            $errors['key'] = ['required'];
        } elseif (mb_strlen($newKey) > KV_MAX_KEY_LENGTH) {
            $errors['key'] = ['must be at most ' . KV_MAX_KEY_LENGTH . ' characters'];
        } else {
            $stmt = db()->prepare('SELECT 1 FROM kv_pairs WHERE key = ? AND id <> ?');
            $stmt->execute([$newKey, $row['id']]);
            if ($stmt->fetch() !== false) {
                $errors['key'] = ['already exists'];
            } else {
                $sets[] = 'key = :key';
                $params['key'] = $newKey;
            }
        }
    }

    if (array_key_exists('value', $body)) {
        $json = kv_encode_value($body, $errors);

        if (!isset($errors['value'])) {
            $sets[] = 'value_json = :value_json';
            $params['value_json'] = $json;
        }
    }

    if (array_key_exists('schema', $body)) {
        $schema = $body['schema'];

        if ($schema === null) {
            $sets[] = 'schema_json = NULL';
        } else {
            $schemaJson = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($schemaJson === false) {
                $errors['schema'] = ['must be valid JSON'];
            } elseif (strlen($schemaJson) > 65536) {
                $errors['schema'] = ['too large (max 64 KB)'];
            } else {
                $sets[] = 'schema_json = :schema_json';
                $params['schema_json'] = $schemaJson;
            }
        }
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    if ($sets !== []) {
        $sets[] = 'updated_by = :uid';
        $params['uid'] = current_user()['id'];
        $sets[] = 'updated_at = datetime(\'now\')';
        $params['id'] = $row['id'];
        db()->prepare('UPDATE kv_pairs SET ' . implode(', ', $sets) . ' WHERE id = :id')
            ->execute($params);
    }

    $finalKey = $params['key'] ?? $row['key'];
    json_response(['kv' => kv_payload(kv_fetch($finalKey))]);
}

function api_kvs_delete(string $method): never
{
    if ($method !== 'DELETE') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $row = kv_fetch((string) request_param('key', ''));

    if ($row === null) {
        json_response(['error' => 'kv pair not found'], 404);
    }

    kv_require_owner_admin($row);

    db()->prepare('DELETE FROM kv_pairs WHERE id = ?')->execute([(int) $row['id']]);

    json_response(['ok' => true]);
}

function api_kvs_grants(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $row = kv_fetch((string) request_param('key', ''));

    if ($row === null) {
        json_response(['error' => 'kv pair not found'], 404);
    }

    kv_require_owner_admin($row);

    $stmt = db()->prepare(
        'SELECT u.username, u.name, gu.name AS granted_by_name, g.created_at, g.permission, g.note
           FROM kv_grants g
           JOIN users u ON u.id = g.user_id
           LEFT JOIN users gu ON gu.id = g.granted_by
          WHERE g.kv_id = ?
          ORDER BY u.username'
    );
    $stmt->execute([$row['id']]);
    $grantRows = $stmt->fetchAll();

    $items = [];
    $seen = [];

    if ($row['created_by'] !== null) {
        $stmt = db()->prepare('SELECT username, name FROM users WHERE id = ?');
        $stmt->execute([(int) $row['created_by']]);
        $owner = $stmt->fetch();

        if ($owner !== false) {
            $items[] = [
                'username' => $owner['username'],
                'name' => $owner['name'],
                'granted_by_name' => null,
                'created_at' => null,
                'permission' => 'edit',
                'note' => null,
                'kind' => 'owner',
            ];
            $seen[$owner['username']] = true;
        }
    }

    $admins = db()->query(
        'SELECT DISTINCT u.username, u.name
           FROM users u
           JOIN user_roles ur ON ur.user_id = u.id
           JOIN roles r ON r.id = ur.role_id
          WHERE r.code = \'admin\' AND u.is_active = 1
          ORDER BY u.username'
    )->fetchAll();

    foreach ($admins as $admin) {
        if (isset($seen[$admin['username']])) {
            continue;
        }
        $items[] = [
            'username' => $admin['username'],
            'name' => $admin['name'],
            'granted_by_name' => null,
            'created_at' => null,
            'permission' => 'edit',
            'note' => null,
            'kind' => 'admin',
        ];
        $seen[$admin['username']] = true;
    }

    foreach ($grantRows as $grant) {
        if (isset($seen[$grant['username']])) {
            continue;
        }
        $items[] = [
            'username' => $grant['username'],
            'name' => $grant['name'],
            'granted_by_name' => (string) $grant['granted_by_name'],
            'created_at' => $grant['created_at'],
            'permission' => $grant['permission'],
            'note' => $grant['note'] !== null && $grant['note'] !== '' ? $grant['note'] : null,
            'kind' => 'grant',
        ];
    }

    usort(
        $items,
        static fn (array $a, array $b): int => strcasecmp($a['username'], $b['username'])
    );

    json_response(['grants' => $items]);
}

function api_kvs_grant(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $body = read_json_body();
    $row = kv_fetch((string) ($body['key'] ?? ''));

    if ($row === null) {
        json_response(['error' => 'kv pair not found'], 404);
    }

    kv_require_owner_admin($row);

    $username = trim((string) ($body['username'] ?? ''));

    if ($username === '') {
        json_response(['error' => 'username is required'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM users WHERE username = ? AND is_active = 1');
    $stmt->execute([$username]);
    $targetId = $stmt->fetchColumn();

    if ($targetId === false) {
        json_response(['error' => 'user not found'], 404);
    }

    $permission = (string) ($body['permission'] ?? 'view');

    if (!in_array($permission, ['edit', 'view'], true)) {
        json_response(['error' => 'permission must be edit or view'], 422);
    }

    $note = array_key_exists('note', $body) && $body['note'] !== null
        ? trim((string) $body['note'])
        : null;

    if ($note !== null && mb_strlen($note) > 200) {
        json_response(['error' => 'note is too long (max 200 characters)'], 422);
    }

    if ($permission === 'edit' && $username !== '_guest_' && !can((int) $targetId, 'kvs.write')) {
        json_response(['error' => 'user lacks kvs.write permission'], 422);
    }

    $user = current_user();

    $stmt = db()->prepare(
        'INSERT INTO kv_grants (kv_id, user_id, granted_by, permission, note)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(kv_id, user_id)
         DO UPDATE SET granted_by = excluded.granted_by, permission = excluded.permission,
                       note = COALESCE(excluded.note, kv_grants.note)'
    );
    $stmt->execute([(int) $row['id'], (int) $targetId, $user['id'], $permission, $note]);

    json_response(['ok' => true]);
}

function api_kvs_revoke_grant(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $body = read_json_body();
    $row = kv_fetch((string) ($body['key'] ?? ''));

    if ($row === null) {
        json_response(['error' => 'kv pair not found'], 404);
    }

    kv_require_owner_admin($row);

    $username = trim((string) ($body['username'] ?? ''));

    if ($username === '') {
        json_response(['error' => 'username is required'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $targetId = $stmt->fetchColumn();

    if ($targetId === false) {
        json_response(['error' => 'user not found'], 404);
    }

    db()->prepare('DELETE FROM kv_grants WHERE kv_id = ? AND user_id = ?')
        ->execute([(int) $row['id'], (int) $targetId]);

    json_response(['ok' => true]);
}

/* ------------------------------------------------------------------ */
/* Shared helpers                                                     */
/* ------------------------------------------------------------------ */

/**
 * Whether the given email (or null) collides with another user's username
 * or email. Email doubles as a login credential, so both namespaces must
 * stay disjoint to keep sign-in unambiguous.
 */
function email_in_use(?string $email, int $exceptId): bool
{
    if ($email === null || trim($email) === '') {
        return false;
    }

    $stmt = db()->prepare(
        'SELECT 1 FROM users WHERE (username = :e OR email = :e) AND id <> :id'
    );
    $stmt->execute(['e' => trim($email), 'id' => $exceptId]);

    return $stmt->fetch() !== false;
}

/**
 * Whether the given username is taken as another user's email (the
 * username/email namespaces must not overlap).
 */
function username_in_use_as_email(string $username, int $exceptId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM users WHERE email = :u AND id <> :id');
    $stmt->execute(['u' => $username, 'id' => $exceptId]);

    return $stmt->fetch() !== false;
}

/**
 * Number of existing roles among the given ids (used to validate role_ids).
 */
function countRoleIds(array $roleIds): int
{
    if ($roleIds === []) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
    $stmt = db()->prepare('SELECT COUNT(*) FROM roles WHERE id IN (' . $placeholders . ')');
    $stmt->execute($roleIds);

    return (int) $stmt->fetchColumn();
}

/**
 * Replace a user's role set (empty = no roles).
 */
function assign_roles(int $userId, array $roleIds): void
{
    db()->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$userId]);

    $stmt = db()->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)');
    foreach ($roleIds as $roleId) {
        $stmt->execute([$userId, $roleId]);
    }
}

/* ------------------------------------------------------------------ */
/* Sifronts                                                           */
/* ------------------------------------------------------------------ */

/**
 * In dev builds, sifront bundles are also written to disk as plain
 * `dist/<name>.meta.json` companions (see buildfront.php). Return that so the
 * admin UI can show a sifront's required keys and defaults without a
 * re-upload. Returns null when the companion isn't on disk (release builds)
 * so the caller falls back to the DB `meta` column.
 */
function sifront_bundle_meta(string $name): ?array
{
    if (!defined('SIFPRESS_DEV')) {
        return null;
    }

    return sifront_dev_meta($name);
}

function api_sifronts_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $rows = db()->query(
        'SELECT id, name, version, bundle_size, is_virtual, created_at, updated_at'
        . ' FROM sifronts ORDER BY id'
    )->fetchAll();

    $activeId = (string) setting_get('active_sifront_id', '');

    json_response([
        'sifronts' => array_map(
            static fn (array $r): array => [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'version' => (string) $r['version'],
                'has_bundle' => (int) $r['bundle_size'] > 0,
                'bundle_size' => (int) $r['bundle_size'],
                'is_virtual' => (int) $r['is_virtual'] === 1,
                'is_active' => (string) $r['id'] === $activeId,
                'created_at' => (string) $r['created_at'],
                'updated_at' => (string) $r['updated_at'],
            ],
            $rows
        ),
    ]);
}

function api_sifronts_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $id = (int) request_param('id', '0');

    if ($id <= 0) {
        json_response(['error' => 'id is required'], 422);
    }

    $stmt = db()->prepare(
        'SELECT id, name, content, meta, version, bundle_size, is_virtual, created_at, updated_at'
        . ' FROM sifronts WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    if ($row === false) {
        json_response(['error' => 'sifront not found'], 404);
    }

    $activeId = (string) setting_get('active_sifront_id', '');

    $meta = sifront_bundle_meta((string) $row['name']);
    if ($meta === null) {
        $meta = json_decode((string) $row['meta'], true);
    }

    json_response([
        'sifront' => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'content' => (string) $row['content'],
            'version' => (string) $row['version'],
            'has_bundle' => (int) $row['bundle_size'] > 0,
            'bundle_size' => (int) $row['bundle_size'],
            'is_virtual' => (int) $row['is_virtual'] === 1,
            'meta' => $meta,
            'is_active' => (string) $row['id'] === $activeId,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ],
    ]);
}

function api_sifronts_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('sifronts.manage');

    $body = read_json_body();
    $errors = [];

    $name = trim((string) ($body['name'] ?? ''));
    if ($name === '') {
        $errors['name'] = ['name is required'];
    } elseif (mb_strlen($name) > 100) {
        $errors['name'] = ['must be at most 100 characters'];
    }

    $content = (string) ($body['content'] ?? '');
    $bundle = isset($body['bundle']) && is_string($body['bundle']) ? $body['bundle'] : '';
    $meta = isset($body['meta']) ? json_encode($body['meta']) : '{}';
    $version = isset($body['version']) && is_string($body['version']) && $body['version'] !== ''
        ? $body['version']
        : '0.0.0';

    if (strlen($bundle) > SIFRONT_MAX_BUNDLE_BYTES) {
        $errors['bundle'] = ['bundle is too large'];
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    $stmt = db()->prepare(
        'INSERT INTO sifronts (name, content, meta, version, bundle, bundle_size, bundle_hash)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $name,
        $content,
        $meta,
        $version,
        $bundle,
        strlen($bundle),
        $bundle === '' ? '' : md5($bundle),
    ]);
    $id = (int) db()->lastInsertId();

    json_response([
        'sifront' => [
            'id' => $id,
            'name' => $name,
            'content' => $content,
            'version' => $version,
            'has_bundle' => $bundle !== '',
            'bundle_size' => strlen($bundle),
            'is_virtual' => false,
            'meta' => json_decode($meta, true),
            'is_active' => false,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ],
    ]);
}

function api_sifronts_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('sifronts.manage');

    $body = read_json_body();
    $id = (int) ($body['id'] ?? 0);

    if ($id <= 0) {
        json_response(['error' => 'id is required'], 422);
    }

    $stmt = db()->prepare('SELECT id, is_virtual FROM sifronts WHERE id = ?');
    $stmt->execute([$id]);
    $existing = $stmt->fetch();

    if ($existing === false) {
        json_response(['error' => 'sifront not found'], 404);
    }

    if ((int) $existing['is_virtual'] === 1) {
        json_response(['error' => 'the built-in sifront cannot be updated'], 422);
    }

    $sets = [];
    $errors = [];

    if (array_key_exists('name', $body)) {
        $name = trim((string) $body['name']);
        if ($name === '') {
            $errors['name'] = ['name is required'];
        } elseif (mb_strlen($name) > 100) {
            $errors['name'] = ['must be at most 100 characters'];
        } else {
            $sets['name'] = $name;
        }
    }

    if (array_key_exists('content', $body)) {
        $sets['content'] = (string) $body['content'];
    }

    if (array_key_exists('meta', $body)) {
        $sets['meta'] = json_encode($body['meta']);
    }

    if (array_key_exists('bundle', $body) && is_string($body['bundle'])) {
        $bundle = $body['bundle'];

        if (strlen($bundle) > SIFRONT_MAX_BUNDLE_BYTES) {
            $errors['bundle'] = ['bundle is too large'];
        } else {
            $sets['bundle'] = $bundle;
            $sets['bundle_size'] = strlen($bundle);
            $sets['bundle_hash'] = $bundle === '' ? '' : md5($bundle);
        }
    }

    if (array_key_exists('version', $body)) {
        $version = (string) $body['version'];

        if (trim($version) === '') {
            $errors['version'] = ['version is required'];
        } else {
            $sets['version'] = $version;
        }
    }

    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    if ($sets === []) {
        json_response(['error' => 'nothing to update'], 422);
    }

    $sets['updated_at'] = "datetime('now')";

    $setClauses = [];
    $params = [];
    foreach ($sets as $key => $value) {
        if ($key === 'updated_at') {
            $setClauses[] = $key . ' = ' . $value;
        } else {
            $setClauses[] = $key . ' = ?';
            $params[] = $value;
        }
    }
    $params[] = $id;

    db()->prepare(
        'UPDATE sifronts SET ' . implode(', ', $setClauses) . ' WHERE id = ?'
    )->execute($params);

    $stmt = db()->prepare(
        'SELECT id, name, content, meta, version, bundle_size, is_virtual, created_at, updated_at'
        . ' FROM sifronts WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    $activeId = (string) setting_get('active_sifront_id', '');

    json_response([
        'sifront' => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'content' => (string) $row['content'],
            'version' => (string) $row['version'],
            'has_bundle' => (int) $row['bundle_size'] > 0,
            'bundle_size' => (int) $row['bundle_size'],
            'is_virtual' => (int) $row['is_virtual'] === 1,
            'meta' => json_decode((string) $row['meta'], true),
            'is_active' => (string) $row['id'] === $activeId,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ],
    ]);
}

function api_sifronts_delete(string $method): never
{
    if ($method !== 'DELETE') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('sifronts.manage');

    $id = (int) request_param('id', '0');

    if ($id <= 0) {
        json_response(['error' => 'id is required'], 422);
    }

    $stmt = db()->prepare('SELECT is_virtual FROM sifronts WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    if ($row === false) {
        json_response(['error' => 'sifront not found'], 404);
    }

    if ((int) $row['is_virtual'] === 1) {
        json_response(['error' => 'the built-in sifront cannot be deleted'], 422);
    }

    $activeId = (string) setting_get('active_sifront_id', '');
    if ((string) $id === $activeId) {
        json_response(['error' => 'cannot delete the active sifront'], 422);
    }

    db()->prepare('DELETE FROM sifronts WHERE id = ?')->execute([$id]);

    json_response(['ok' => true]);
}

function api_sifronts_activate(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('sifronts.manage');

    $body = read_json_body();
    $id = (int) ($body['id'] ?? 0);

    if ($id <= 0) {
        json_response(['error' => 'id is required'], 422);
    }

    $stmt = db()->prepare('SELECT id FROM sifronts WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->fetch() === false) {
        json_response(['error' => 'sifront not found'], 404);
    }

    setting_set('active_sifront_id', (string) $id);

    json_response(['ok' => true, 'active_sifront_id' => $id]);
}

/* ------------------------------------------------------------------ */
/* Web fetch (AI assistant)                                           */
/* ------------------------------------------------------------------ */

/**
 * Build a human-readable error from a markdown.new failure response,
 * preferring the service's own `error` field over the raw HTTP status.
 */
function web_fetch_error(string $body, int $status, string $transportError = ''): string
{
    if ($transportError !== '') {
        return 'network: ' . $transportError;
    }

    $decoded = json_decode($body, true);

    if (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])) {
        return 'markdown.new: ' . $decoded['error'];
    }

    return 'markdown.new returned HTTP ' . $status;
}

/**
 * Relay a page through markdown.new, which fetches it and converts it to
 * markdown. The browser cannot call markdown.new directly (CORS), so the
 * admin API proxies it. The caller's User-Agent is forwarded because
 * markdown.new varies its response by agent.
 *
 * Returns ['content' => ?string, 'error' => ?string].
 */
function web_fetch_markdown(string $url, string $userAgent): array
{
    $endpoint = WEB_FETCH_ENDPOINT . '/' . $url;
    $body = null;
    $error = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);

        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => WEB_FETCH_TIMEOUT,
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_HTTPHEADER => ['Accept: text/markdown, text/plain;q=0.9, */*;q=0.8'],
            ]);
            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = (string) curl_error($ch);
            curl_close($ch);

            if ($result !== false && $status >= 200 && $status < 300) {
                $body = $result;
            } else {
                $error = web_fetch_error(
                    $result === false ? '' : (string) $result,
                    $status,
                    $curlError
                );
            }
        }
    }

    if ($body === null && $error === null && ini_get('allow_url_fopen')) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => WEB_FETCH_TIMEOUT,
                'follow_location' => 1,
                'max_redirects' => 3,
                'user_agent' => $userAgent,
                'header' => "Accept: text/markdown, text/plain;q=0.9, */*;q=0.8\r\n",
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $result = @file_get_contents($endpoint, false, $context);
        $status = 0;

        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        if ($result !== false && $status >= 200 && $status < 300) {
            $body = $result;
        } elseif ($result === false && $status === 0) {
            $error = 'network: could not reach markdown.new';
        } else {
            $error = web_fetch_error($result === false ? '' : (string) $result, $status);
        }
    }

    if ($body === null) {
        return ['content' => null, 'error' => $error ?? 'network: no HTTP transport available'];
    }

    return ['content' => substr($body, 0, WEB_FETCH_MAX_BYTES), 'error' => null];
}

function api_web_fetch(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    $body = read_json_body();
    $url = trim((string) ($body['url'] ?? ''));

    if (!preg_match('#^https?://#i', $url)) {
        json_response(['error' => 'url must be an absolute http(s) URL'], 422);
    }

    $userAgent = trim((string) ($body['user_agent'] ?? ''));

    if ($userAgent === '') {
        $userAgent = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /* Never let a supplied User-Agent inject extra headers. */
    $userAgent = trim(str_replace(["\r", "\n"], '', $userAgent));

    if ($userAgent === '') {
        $userAgent = APP_NAME . '/' . APP_VERSION;
    }

    $result = web_fetch_markdown($url, $userAgent);

    if ($result['content'] === null) {
        json_response(['error' => $result['error'], 'url' => $url], 502);
    }

    json_response(['url' => $url, 'content' => $result['content']]);
}

/* ------------------------------------------------------------------ */
/* Writebox (personal scratch notes, docs/writebox.md)                */
/* ------------------------------------------------------------------ */

/**
 * Validate a user-chosen CSS font-family string. Free-form on purpose
 * ("Comic Code", "Georgia, serif", …), but bounded and character-restricted:
 * it is interpolated into a CSS value, so braces/semicolons/urls and
 * control characters are refused to keep it a font list and nothing else.
 */
function validate_writebox_font(string $font): ?string
{
    if ($font === '') {
        return null;
    }
    if (mb_strlen($font) > 200) {
        return 'must be at most 200 characters';
    }
    if (!preg_match('/^[\\w\\s\'".,\\-]+$/u', $font)) {
        return 'may only contain letters, numbers, spaces, quotes, dots, commas and dashes';
    }

    return null;
}

/**
 * One writebox note for the API. List rows carry an excerpt instead of the
 * full body; `$withContent` decides which shape is emitted.
 */
function writebox_payload(array $note, bool $withContent): array
{
    $payload = [
        'id' => (int) $note['id'],
        'title' => (string) $note['title'],
        'font_family' => (string) ($note['font_family'] ?? ''),
        'created_by' => (int) $note['created_by'],
        'created_at' => $note['created_at'],
        'updated_at' => $note['updated_at'],
    ];

    if ($withContent) {
        $payload['content_md'] = (string) $note['content_md'];
    } else {
        $payload['excerpt'] = writebox_excerpt((string) $note['content_md']);
    }

    return $payload;
}

/** Strip markdown to a short plain-text preview for list rows. */
function writebox_excerpt(string $markdown, int $max = 160): string
{
    $plain = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $markdown);
    $plain = preg_replace('/```.*?```/s', ' ', $plain);
    $plain = preg_replace('/^\s{0,3}#{1,6}\s+/m', ' ', $plain);
    $plain = preg_replace('/[`*_>|#~\[\]()-]/', ' ', $plain);
    $plain = preg_replace('/\s+/', ' ', $plain);
    $plain = trim((string) $plain);

    return mb_strlen($plain) > $max ? mb_substr($plain, 0, $max) . '…' : $plain;
}

function fetch_writebox_note(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM writebox_notes WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * Writebox notes are personal: only the author (or an admin) may read or
 * change a note, and the list only ever shows the caller's own notes.
 */
function writebox_can_access(array $user, array $note): bool
{
    return is_admin($user) || (int) $note['created_by'] === (int) $user['id'];
}

function api_writebox_list(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $user = current_user();

    $page = max(1, (int) request_param('page', '1'));
    $perPage = min(100, max(1, (int) request_param('per_page', '20')));
    $q = trim((string) request_param('q', ''));

    $where = 'created_by = :uid';
    $params = ['uid' => (int) $user['id']];

    if ($q !== '') {
        $where .= ' AND (title LIKE :q OR content_md LIKE :q)';
        $params['q'] = '%' . $q . '%';
    }

    $countStmt = db()->prepare("SELECT COUNT(*) FROM writebox_notes WHERE $where");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = db()->prepare(
        "SELECT * FROM writebox_notes WHERE $where
         ORDER BY updated_at DESC, id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    json_response([
        'items' => array_map(
            static fn (array $row): array => writebox_payload($row, false),
            $stmt->fetchAll()
        ),
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
    ]);
}

function api_writebox_get(string $method): never
{
    if ($method !== 'GET') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $note = fetch_writebox_note((int) request_param('id', '0'));

    if ($note === null) {
        json_response(['error' => 'note not found'], 404);
    }
    if (!writebox_can_access(current_user(), $note)) {
        json_response(['error' => 'forbidden'], 403);
    }

    json_response(['note' => writebox_payload($note, true)]);
}

function api_writebox_create(string $method): never
{
    if ($method !== 'POST') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $user = current_user();
    $body = read_json_body();

    $title = trim((string) ($body['title'] ?? ''));
    $content = (string) ($body['content_md'] ?? '');
    $fontFamily = trim((string) ($body['font_family'] ?? ''));

    $errors = [];
    if (mb_strlen($title) > 200) {
        $errors['title'] = ['must be at most 200 characters'];
    }
    if (strlen($content) > 1024 * 1024) {
        $errors['content_md'] = ['too large (max 1 MB)'];
    }
    $fontError = validate_writebox_font($fontFamily);
    if ($fontError !== null) {
        $errors['font_family'] = [$fontError];
    }
    if ($errors !== []) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }

    if ($title === '') {
        $title = gmdate('Y-m-d H:i');
    }

    $stmt = db()->prepare(
        'INSERT INTO writebox_notes (title, content_md, font_family, created_by) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$title, $content, $fontFamily, $user['id']]);

    json_response(['note' => writebox_payload(fetch_writebox_note((int) db()->lastInsertId()), true)], 201);
}

function api_writebox_update(string $method): never
{
    if ($method !== 'PATCH') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $user = current_user();
    $body = read_json_body();

    $id = (int) ($body['id'] ?? request_param('id', '0'));
    $note = fetch_writebox_note($id);

    if ($note === null) {
        json_response(['error' => 'note not found'], 404);
    }
    if (!writebox_can_access($user, $note)) {
        json_response(['error' => 'forbidden'], 403);
    }

    $fields = [];
    $params = [];
    $errors = [];

    if (array_key_exists('title', $body)) {
        $title = trim((string) $body['title']);
        if (mb_strlen($title) > 200) {
            $errors['title'] = ['must be at most 200 characters'];
        }
        $fields[] = 'title = :title';
        $params['title'] = $title;
    }
    if (array_key_exists('content_md', $body)) {
        $content = (string) $body['content_md'];
        if (strlen($content) > 1024 * 1024) {
            $errors['content_md'] = ['too large (max 1 MB)'];
        }
        $fields[] = 'content_md = :content_md';
        $params['content_md'] = $content;
    }
    if (array_key_exists('font_family', $body)) {
        $fontFamily = trim((string) $body['font_family']);
        $fontError = validate_writebox_font($fontFamily);
        if ($fontError !== null) {
            $errors['font_family'] = [$fontError];
        }
        $fields[] = 'font_family = :font_family';
        $params['font_family'] = $fontFamily;
    }

    if (!empty($errors)) {
        json_response(['error' => 'validation failed', 'errors' => $errors], 422);
    }
    if ($fields === []) {
        json_response(['error' => 'nothing to update'], 422);
    }

    $params['id'] = $id;
    db()->prepare(
        'UPDATE writebox_notes SET ' . implode(', ', $fields) . ", updated_at = datetime('now') WHERE id = :id"
    )->execute($params);

    json_response(['note' => writebox_payload(fetch_writebox_note($id), true)]);
}

function api_writebox_delete(string $method): never
{
    if ($method !== 'DELETE') {
        json_response(['error' => 'Method not allowed'], 405);
    }

    require_permission('pages.write');
    $user = current_user();

    $id = (int) request_param('id', '0');
    $note = fetch_writebox_note($id);

    if ($note === null) {
        json_response(['error' => 'note not found'], 404);
    }
    if (!writebox_can_access($user, $note)) {
        json_response(['error' => 'forbidden'], 403);
    }

    db()->prepare('DELETE FROM writebox_notes WHERE id = ?')->execute([$id]);

    json_response(['ok' => true]);
}

/* ------------------------------------------------------------------ */
/* Router                                                             */
/* ------------------------------------------------------------------ */

function handle_api(string $action, string $method): never
{
    /*
     * While migrations are pending, the schema does not exist yet
     * (no sessions/users tables), so any auth lookup would fatal.
     * Serve only system.status and answer everything else with 503,
     * WITHOUT ever resolving the current user.
     */
    if (db_needs_migration()) {
        if ($action === 'system.status') {
            api_system_status($method);
        }

        $v = db_version();
        json_response([
            'error' => 'migration_required',
            'version' => $v['applied'],
            'latest' => $v['latest'],
        ], 503);
    }

    $public = [
        'index',
        'auth.login',
        'auth.me',
        'auth.providers',
        'system.status',
        'settings.get',
        'tracking.get',
        'pages.list',
        'pages.get',
        'pages.search',
        'tags.list',
        'kvs.list',
        'kvs.get',
        'kvs.batchGet',
    ];

    if (!in_array($action, $public, true)) {
        require_auth();
    }

    $user = current_user();

    if ($user !== null && $user['must_change_password']
        && !in_array($action, ['auth.changePassword', 'auth.logout', 'auth.me'], true)) {
        json_response(['error' => 'password_change_required'], 403);
    }

    switch ($action) {
        case '':
        case 'index':
            json_response([
                'name' => APP_NAME,
                'status' => 'ok',
                'api' => true,
                'actions' => [
                    'auth.login', 'auth.logout', 'auth.me', 'auth.changePassword',
                    'auth.profile', 'auth.avatar',
                    'auth.providers', 'auth.identities', 'auth.unlinkIdentity',
                    'system.status',
                    'settings.get', 'settings.update',
                    'social.get',
                    'tracking.get', 'tracking.update',
                    'pages.list', 'pages.get', 'pages.create', 'pages.update',
                    'pages.setFlags',
                    'pages.delete', 'pages.search', 'pages.revisions', 'pages.revision.get', 'pages.revision.diff', 'pages.revision.restore',
                    'pages.grants', 'pages.grant', 'pages.revokeGrant',
                    'pages.ownerCandidates',
                    'users.list', 'users.create', 'users.update', 'users.setRoles',
                    'users.setPermissions',
                    'roles.list', 'tags.list',
                    'web.fetch',
                    'assets.list', 'assets.get', 'assets.create', 'assets.update',
                    'assets.upload.create', 'assets.upload.part',
                    'assets.upload.complete', 'assets.upload.cancel',
                    'assets.delete',
                    'assets.grants', 'assets.grant', 'assets.revokeGrant',
                    'kvs.list', 'kvs.get', 'kvs.create', 'kvs.update', 'kvs.delete',
                    'kvs.grants', 'kvs.grant', 'kvs.revokeGrant',
                    'sifronts.list', 'sifronts.get', 'sifronts.create', 'sifronts.update',
                    'sifronts.delete', 'sifronts.activate',
                ],
            ]);

        case 'auth.login':
            api_auth_login($method);

        case 'auth.logout':
            api_auth_logout($method);

        case 'auth.me':
            api_auth_me($method);

        case 'auth.changePassword':
            api_auth_change_password($method);

        case 'auth.profile':
            api_auth_profile($method);

        case 'auth.avatar':
            api_auth_avatar($method);

        case 'auth.providers':
            api_auth_social_providers($method);

        case 'auth.identities':
            api_auth_identities($method);

        case 'auth.unlinkIdentity':
            api_auth_unlink_identity($method);

        case 'social.get':
            api_social_get($method);

        case 'system.status':
            api_system_status($method);

        case 'settings.get':
            api_settings_get($method);

        case 'settings.update':
            api_settings_update($method);

        case 'tracking.get':
            api_tracking_get($method);

        case 'tracking.update':
            api_tracking_update($method);

        case 'pages.list':
            api_pages_list($method);

        case 'pages.get':
            api_pages_get($method);

        case 'pages.create':
            api_pages_create($method);

        case 'pages.update':
            api_pages_update($method);

        case 'pages.setFlags':
            api_pages_set_flags($method);

        case 'pages.delete':
            api_pages_delete($method);

        case 'pages.search':
            api_pages_search($method);

        case 'pages.revisions':
            api_pages_revisions($method);

        case 'pages.revision.get':
            api_pages_revision_get($method);

        case 'pages.revision.diff':
            api_pages_revision_diff($method);

        case 'pages.revision.restore':
            api_pages_revision_restore($method);

        case 'pages.grants':
            api_pages_grants($method);

        case 'pages.grant':
            api_pages_grant($method);

        case 'pages.revokeGrant':
            api_pages_revoke_grant($method);

        case 'pages.ownerCandidates':
            api_pages_owner_candidates($method);

        case 'writebox.list':
            api_writebox_list($method);

        case 'writebox.get':
            api_writebox_get($method);

        case 'writebox.create':
            api_writebox_create($method);

        case 'writebox.update':
            api_writebox_update($method);

        case 'writebox.delete':
            api_writebox_delete($method);

        case 'users.list':
            api_users_list($method);

        case 'users.create':
            api_users_create($method);

        case 'users.update':
            api_users_update($method);

        case 'users.setRoles':
            api_users_set_roles($method);

        case 'users.setPermissions':
            api_users_set_permissions($method);

        case 'roles.list':
            api_roles_list($method);

        case 'tags.list':
            api_tags_list($method);

        case 'web.fetch':
            api_web_fetch($method);

        case 'assets.list':
            api_assets_list($method);

        case 'assets.get':
            api_assets_get($method);

        case 'assets.create':
            api_assets_create($method);

        case 'assets.upload.create':
            api_assets_upload_create($method);

        case 'assets.upload.part':
            api_assets_upload_part($method);

        case 'assets.upload.complete':
            api_assets_upload_complete($method);

        case 'assets.upload.cancel':
            api_assets_upload_cancel($method);

        case 'assets.update':
            api_assets_update($method);

        case 'assets.delete':
            api_assets_delete($method);

        case 'assets.grants':
            api_assets_grants($method);

        case 'assets.grant':
            api_assets_grant($method);

        case 'assets.revokeGrant':
            api_assets_revoke_grant($method);

        case 'kvs.list':
            api_kvs_list($method);

        case 'kvs.get':
            api_kvs_get($method);

        case 'kvs.batchGet':
            api_kvs_batch_get($method);

        case 'kvs.create':
            api_kvs_create($method);

        case 'kvs.update':
            api_kvs_update($method);

        case 'kvs.delete':
            api_kvs_delete($method);

        case 'kvs.grants':
            api_kvs_grants($method);

        case 'kvs.grant':
            api_kvs_grant($method);

        case 'kvs.revokeGrant':
            api_kvs_revoke_grant($method);

        case 'sifronts.list':
            api_sifronts_list($method);

        case 'sifronts.get':
            api_sifronts_get($method);

        case 'sifronts.create':
            api_sifronts_create($method);

        case 'sifronts.update':
            api_sifronts_update($method);

        case 'sifronts.delete':
            api_sifronts_delete($method);

        case 'sifronts.activate':
            api_sifronts_activate($method);

        default:
            json_response(['error' => 'Unknown API action'], 404);
    }
}
