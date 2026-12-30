-- Import this file INTO the database you want:
--     mysql -u root <database> < schema.sql
-- The database is NOT created or selected here: a hard-coded name meant an
-- install with a different database name imported into gallery_mvc and left
-- the new database empty.

-- Allow forward references: several tables carry foreign keys to tables
-- defined later in this file (e.g. subscriptions -> payment_processors).
-- Re-enabled at the end so a full import ends in the default state.
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('super_admin', 'admin', 'editor', 'moderator', 'viewer', 'user') NOT NULL DEFAULT 'user',
    status        ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    -- A deleted account is anonymised and kept, so the financial ledger
    -- (subscriptions, purchases) that points at it survives.
    deleted_at    DATETIME NULL,
    session_version INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME NULL DEFAULT NULL,
    last_seen_at DATETIME NULL DEFAULT NULL,
    date_of_birth DATE NULL DEFAULT NULL,
    age_verified  TINYINT(1) NOT NULL DEFAULT 0,
    age_verified_at DATETIME NULL DEFAULT NULL,
    email_verified_at DATETIME NULL DEFAULT NULL,
    email_verification_token CHAR(64) NULL DEFAULT NULL,
    chat_muted_until DATETIME NULL DEFAULT NULL,
    -- A blocked member cannot send chat messages. They can still read, and
    -- the operator can unblock them.
    chat_blocked_until DATETIME NULL DEFAULT NULL,
    marketing_opt_out TINYINT(1) NOT NULL DEFAULT 0,
    notify_new_gallery TINYINT(1) NOT NULL DEFAULT 1,
    notify_live TINYINT(1) NOT NULL DEFAULT 1,
    notify_chat_reply TINYINT(1) NOT NULL DEFAULT 1,
    signup_source_link_id INT UNSIGNED NULL DEFAULT NULL,
    signup_trial_link_id INT UNSIGNED NULL DEFAULT NULL,
    signup_trial_code VARCHAR(24) NULL DEFAULT NULL,
    referral_code CHAR(12) NULL DEFAULT NULL,
    UNIQUE KEY uq_users_referral_code (referral_code),
    INDEX idx_users_signup_trial (signup_trial_link_id),
    CONSTRAINT fk_users_traffic_link FOREIGN KEY (signup_source_link_id)
        REFERENCES traffic_links(id) ON DELETE SET NULL,
    CONSTRAINT fk_users_trial_link FOREIGN KEY (signup_trial_link_id)
        REFERENCES trial_links(id) ON DELETE SET NULL,
    referred_by_user_id INT UNSIGNED NULL DEFAULT NULL,
    referred_by_rewarded_at DATETIME NULL DEFAULT NULL,
    utm_source   VARCHAR(120) NULL,
    utm_medium   VARCHAR(120) NULL,
    utm_campaign VARCHAR(120) NULL,
    utm_content  VARCHAR(120) NULL,
    utm_term     VARCHAR(120) NULL,
    billing_first_name VARCHAR(100) NULL DEFAULT NULL,
    billing_last_name  VARCHAR(100) NULL DEFAULT NULL,
    billing_address_line1 VARCHAR(255) NULL DEFAULT NULL,
    billing_address_line2 VARCHAR(255) NULL DEFAULT NULL,
    billing_city   VARCHAR(100) NULL DEFAULT NULL,
    billing_state  VARCHAR(50) NULL DEFAULT NULL,
    billing_zip    VARCHAR(20) NULL DEFAULT NULL,
    billing_country VARCHAR(2) NULL DEFAULT NULL,
    payment_customer_id VARCHAR(255) NULL DEFAULT NULL,
    card_last_four CHAR(4) NULL DEFAULT NULL,
    card_brand     VARCHAR(20) NULL DEFAULT NULL,
    card_exp_month TINYINT NULL DEFAULT NULL,
    card_exp_year  SMALLINT NULL DEFAULT NULL,
    flag          VARCHAR(32) NULL DEFAULT NULL,
    theme_preset  VARCHAR(120) NULL,
    totp_secret   CHAR(64) NULL DEFAULT NULL,
    totp_enabled  TINYINT(1) NOT NULL DEFAULT 0,
    totp_verified_at DATETIME NULL DEFAULT NULL,
    totp_last_step BIGINT UNSIGNED NULL DEFAULT NULL,
    recovery_email_sent_at DATETIME NULL,
    INDEX idx_users_email_verification_token (email_verification_token),
    INDEX idx_users_role_status (role, status),
    INDEX idx_users_created_at (created_at),
    INDEX idx_users_deleted (deleted_at)
);

CREATE TABLE IF NOT EXISTS support_messages (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NULL,
    email      VARCHAR(255) NOT NULL,
    subject    VARCHAR(255) NOT NULL,
    message    TEXT NOT NULL,
    status     ENUM('new', 'read', 'postponed', 'resolved', 'ignored') NOT NULL DEFAULT 'new',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    user_read_at DATETIME NULL DEFAULT NULL,
    INDEX idx_support_messages_user (user_id),
    INDEX idx_support_messages_status (status),
    INDEX idx_support_messages_created (created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS support_replies (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id   BIGINT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    author_role ENUM('user', 'admin') NOT NULL,
    message     TEXT NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_support_replies_ticket_date (ticket_id, created_at),
    FOREIGN KEY (ticket_id) REFERENCES support_messages(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS saved_searches (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    query      VARCHAR(255) NOT NULL,
    type       VARCHAR(10) NOT NULL DEFAULT '',
    sort       VARCHAR(20) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_saved_search (user_id, query, type, sort),
    INDEX idx_saved_searches_user_created (user_id, created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS galleries (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title        VARCHAR(255) NOT NULL,
    description  TEXT,
    type         VARCHAR(10) NOT NULL DEFAULT 'images',
    min_level    INT UNSIGNED NOT NULL DEFAULT 0,
    is_nsfw      TINYINT(1) NOT NULL DEFAULT 1,
    is_fanart    TINYINT(1) NOT NULL DEFAULT 0,
    is_xxx       TINYINT(1) NOT NULL DEFAULT 0,
    is_secret    TINYINT(1) NOT NULL DEFAULT 0,
    is_test      TINYINT(1) NOT NULL DEFAULT 0,
    published_at DATETIME NULL DEFAULT NULL,
    notified_at  DATETIME NULL DEFAULT NULL,
    views        INT UNSIGNED NOT NULL DEFAULT 0,
    unique_views INT UNSIGNED NOT NULL DEFAULT 0,
    featured     TINYINT(1)   NOT NULL DEFAULT 0,
    ppv_price    DECIMAL(10,2) NULL DEFAULT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at   DATETIME NULL,
    INDEX idx_galleries_listing (deleted_at, published_at, created_at),
    INDEX idx_galleries_secret (is_secret),
    INDEX idx_galleries_published (published_at),
    INDEX idx_galleries_views (views),
    INDEX idx_galleries_test (is_test, notified_at),
    FULLTEXT KEY ft_search (title, description)
);

CREATE TABLE IF NOT EXISTS gallery_user_access (
    gallery_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (gallery_id, user_id),
    INDEX idx_gallery_user_access_user (user_id),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS photos (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    filename     VARCHAR(255) NOT NULL,
    is_video     TINYINT(1) NOT NULL DEFAULT 0,
    hash         CHAR(40) NOT NULL UNIQUE,
    caption      VARCHAR(255) NOT NULL DEFAULT '',
    link         VARCHAR(500) NOT NULL DEFAULT '',
    duration_seconds INT UNSIGNED NULL DEFAULT NULL,
    width        SMALLINT UNSIGNED NULL DEFAULT NULL,
    height       SMALLINT UNSIGNED NULL DEFAULT NULL,
    rotation     SMALLINT NOT NULL DEFAULT 0,
    views        INT UNSIGNED NOT NULL DEFAULT 0,
    unique_views INT UNSIGNED NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_photos_media_created (is_video, created_at),
    INDEX idx_photos_filename (filename),
    INDEX idx_photos_views (views),
    -- The caption is the descriptive text of an image, and the search
    -- covers it.
    FULLTEXT KEY ft_caption (caption)
);

CREATE TABLE IF NOT EXISTS gallery_photo (
    gallery_id INT UNSIGNED NOT NULL,
    photo_id   INT UNSIGNED NOT NULL,
    position   INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (gallery_id, photo_id),
    INDEX idx_gallery_photo_pos (gallery_id, position),
    INDEX idx_gallery_photo_pos_photo (gallery_id, position, photo_id),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE,
    FOREIGN KEY (photo_id)   REFERENCES photos(id)   ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS login_attempts (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email        VARCHAR(255) NOT NULL,
    ip           VARCHAR(45) NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_ip_time (email, ip, attempted_at),
    INDEX idx_login_attempts_at (attempted_at)
);

CREATE TABLE IF NOT EXISTS user_notes (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    author_id  INT UNSIGNED NULL,
    body       TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_notes_user (user_id)
);

CREATE TABLE IF NOT EXISTS storage_snapshots (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    captured_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    uploads_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    photos_count INT UNSIGNED NOT NULL DEFAULT 0,
    video_count INT UNSIGNED NOT NULL DEFAULT 0,
    INDEX idx_storage_snapshots_at (captured_at)
);


CREATE TABLE IF NOT EXISTS categories (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(100) NOT NULL UNIQUE,
    slug       VARCHAR(120) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FULLTEXT KEY ft_name (name)
);

CREATE TABLE IF NOT EXISTS gallery_category (
    gallery_id  INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (gallery_id, category_id),
    INDEX category_id (category_id),
    INDEX idx_gallery_category_category (category_id),
    FOREIGN KEY (gallery_id)  REFERENCES galleries(id)  ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_favorite_categories (
    user_id     INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, category_id),
    FOREIGN KEY (user_id)     REFERENCES users(id)     ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS gallery_favorites (
    user_id    INT UNSIGNED NOT NULL,
    gallery_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, gallery_id),
    INDEX idx_gallery_favorites_user_created (user_id, created_at),
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS collections (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    name       VARCHAR(120) NOT NULL,
    -- A random token: /collections/{id}/s/{token} shows the set to somebody
    -- else, and the owner can clear it to kill the link.
    share_token CHAR(32) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_collections_user (user_id),
    UNIQUE KEY uq_collections_share_token (share_token),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collection_items (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    collection_id INT UNSIGNED NOT NULL,
    gallery_id    INT UNSIGNED NULL DEFAULT NULL,
    photo_id      INT UNSIGNED NULL DEFAULT NULL,
    position      INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_collection_item (collection_id, gallery_id),
    UNIQUE KEY uq_collection_photo (collection_id, photo_id),
    INDEX idx_collection_items_order (collection_id, position, id),
    FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE,
    FOREIGN KEY (photo_id) REFERENCES photos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gallery_viewers (
    user_id    INT UNSIGNED NOT NULL,
    gallery_id INT UNSIGNED NOT NULL,
    viewed_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, gallery_id),
    INDEX idx_gallery_viewers_user_viewed (user_id, viewed_at),
    INDEX idx_gallery_viewers_user_viewed_at (user_id, viewed_at, gallery_id),
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS photo_viewers (
    user_id  INT UNSIGNED NOT NULL,
    photo_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, photo_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (photo_id) REFERENCES photos(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS admin_logs (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED NULL,
    action        VARCHAR(40) NOT NULL,
    entity_type   VARCHAR(40) NOT NULL,
    entity_id     INT UNSIGNED NULL,
    description   VARCHAR(500) NOT NULL,
    before_json   LONGTEXT NULL,
    after_json    LONGTEXT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    rolled_back_at DATETIME NULL,
    rollback_by   INT UNSIGNED NULL,
    INDEX idx_admin_logs_created (created_at),
    INDEX idx_admin_logs_entity (entity_type, entity_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (rollback_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS category_views (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_catviews_category_created (category_id, created_at),
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)     REFERENCES users(id)     ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS search_stats (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    term       VARCHAR(255) NOT NULL,
    -- 1 when the search found something. The "popular searches" come from
    -- the ones that hit; the ones that missed are what the site does NOT have.
    found      TINYINT(1) NOT NULL DEFAULT 0,
    -- 1 when the admin dismissed this term: it is not offered as a new
    -- category any more, but the search history is kept.
    dismissed  TINYINT(1) NOT NULL DEFAULT 0,
    user_id    INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_searchstats_term_created (term, created_at),
    INDEX idx_searchstats_found_term (found, term),
    INDEX idx_searchstats_found_dismissed (found, dismissed, term),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS plans (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(100) NOT NULL,
    slug          VARCHAR(120) NOT NULL UNIQUE,
    price         DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    billing_cycle ENUM('monthly', 'yearly', 'lifetime') NOT NULL DEFAULT 'monthly',
    description   VARCHAR(500) NOT NULL DEFAULT '',
    sort_order    INT NOT NULL DEFAULT 0,
    level         INT NOT NULL DEFAULT 1,
    braintree_plan_id VARCHAR(64) NULL DEFAULT NULL,
    checkout_processor ENUM('auto','paypal','braintree','offline') NOT NULL DEFAULT 'auto',
    active        TINYINT(1) NOT NULL DEFAULT 1,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    can_view_galleries TINYINT(1) NOT NULL DEFAULT 1,
    can_favorite       TINYINT(1) NOT NULL DEFAULT 0,
    can_upload         TINYINT(1) NOT NULL DEFAULT 0,
    can_custom_theme   TINYINT(1) NOT NULL DEFAULT 0,
    can_download       TINYINT(1) NOT NULL DEFAULT 0,
    can_comment        TINYINT(1) NOT NULL DEFAULT 0,
    can_comment_guest  TINYINT(1) NOT NULL DEFAULT 0,
    can_chat           TINYINT(1) NOT NULL DEFAULT 0,
    max_upload_size_mb INT UNSIGNED NOT NULL DEFAULT 100,
    max_favorites      INT UNSIGNED NOT NULL DEFAULT 10
);

CREATE TABLE IF NOT EXISTS subscriptions (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    membership_number VARCHAR(20) NULL UNIQUE,
    user_id     INT UNSIGNED NOT NULL,
    plan_id     INT UNSIGNED NOT NULL,
    status      ENUM('pending', 'active', 'cancelled', 'expired', 'past_due') NOT NULL DEFAULT 'pending',
    past_due_at DATETIME NULL,
    -- A pause is a property of the term, not a status: while paused_until is
    -- in the future the access predicates exclude the row, and expires_at was
    -- moved forward by the whole pause (see 101_subscription_pause.sql).
    paused_at    DATETIME NULL DEFAULT NULL,
    paused_until DATETIME NULL DEFAULT NULL,
    starts_at   DATETIME NULL,
    expires_at  DATETIME NULL,
    sale_id     INT UNSIGNED NULL,
    sale_code_id INT UNSIGNED NULL,
    price_paid  DECIMAL(10,2) NULL,
    access_level INT NULL,
    payment_processor_id INT UNSIGNED NULL,
    transaction_ref VARCHAR(255) NULL,
    -- The payment that was last counted. A renewal postback for the same
    -- payment must not grant a second period.
    last_payment_ref VARCHAR(120) NULL,
    -- How many billing periods this subscription has been granted.
    periods_granted INT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_subscriptions_user (user_id),
    INDEX idx_subscriptions_status (status),
    INDEX idx_subscriptions_status_expires (status, expires_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE,
    FOREIGN KEY (payment_processor_id) REFERENCES payment_processors(id) ON DELETE SET NULL
);

-- One row per actual charge. Revenue is summed from here, not from the
-- subscriptions row: a subscription only carries its first payment, so a
-- renewal used to be invisible to every report (see 104_subscription_charges).
CREATE TABLE IF NOT EXISTS subscription_charges (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    amount          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    currency        CHAR(3) NOT NULL DEFAULT 'USD',
    gateway         VARCHAR(20) NULL DEFAULT NULL,
    reference       VARCHAR(160) NOT NULL,
    kind            ENUM('initial', 'renewal', 'adjustment') NOT NULL DEFAULT 'initial',
    paid_at         DATETIME NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sub_charges_reference (subscription_id, reference),
    KEY idx_sub_charges_paid_at (paid_at),
    KEY idx_sub_charges_user (user_id),
    -- No FK on subscription_id: installations differ on whether
    -- subscriptions.id is INT or INT UNSIGNED. Subscription::delete() cleans
    -- the charges up instead.
    CONSTRAINT fk_sub_charges_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS trial_links (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(24) NOT NULL,
    level TINYINT UNSIGNED NOT NULL DEFAULT 1,
    days INT UNSIGNED NOT NULL DEFAULT 3,
    max_uses INT UNSIGNED NOT NULL DEFAULT 1,
    used_count INT UNSIGNED NOT NULL DEFAULT 0,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_trial_links_code (code),
    CONSTRAINT fk_trial_links_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sales (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id           INT UNSIGNED NOT NULL,
    name              VARCHAR(120) NOT NULL,
    sale_price        DECIMAL(10,2) NOT NULL,
    max_subscriptions INT UNSIGNED NULL,
    ends_at           DATETIME NULL,
    active            TINYINT(1) NOT NULL DEFAULT 1,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sales_plan_active (plan_id, active),
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS sale_codes (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sale_id     INT UNSIGNED NULL,
    name        VARCHAR(120) NULL,
    -- A GIFT code: who bought it, for which plan, and the purchase that paid
    -- for it. The unique key is what makes issuing one code per purchase
    -- idempotent (a NULL is allowed on every ordinary code).
    gift_purchaser_id INT UNSIGNED NULL DEFAULT NULL,
    gift_plan_id      INT UNSIGNED NULL DEFAULT NULL,
    gift_purchase_id  BIGINT UNSIGNED NULL DEFAULT NULL,
    code        VARCHAR(120) NOT NULL UNIQUE,
    max_uses    INT UNSIGNED NULL,
    used_count  INT UNSIGNED NOT NULL DEFAULT 0,
    active      TINYINT(1) NOT NULL DEFAULT 1,
    discount_type VARCHAR(20) NOT NULL DEFAULT 'none',
    discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    upgrade_level INT NULL,
    target_level INT NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sale_codes_gift_purchase (gift_purchase_id),
    INDEX idx_sale_codes_gift_purchaser (gift_purchaser_id),
    FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS payment_processors (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider      VARCHAR(40) NOT NULL,
    name          VARCHAR(120) NOT NULL,
    mode          VARCHAR(10) NOT NULL DEFAULT 'test',
    api_key       TEXT NULL,
    secret_key    TEXT NULL,
    webhook_secret TEXT NULL,
    config_json   TEXT NULL,
    currency      VARCHAR(8) NOT NULL DEFAULT 'USD',
    is_default    TINYINT(1) NOT NULL DEFAULT 0,
    enabled       TINYINT(1) NOT NULL DEFAULT 1,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_payment_processors_enabled (enabled)
);

-- Seed the two standard gateways (disabled until an admin adds keys and
-- enables them, mirroring how production was configured).
INSERT INTO payment_processors (provider, name, mode, currency, is_default, enabled) VALUES
    ('stripe', 'Stripe', 'test', 'USD', 0, 0),
    ('paypal', 'PayPal', 'test', 'USD', 0, 0);

CREATE TABLE IF NOT EXISTS video_projects (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_photo_id  INT UNSIGNED NOT NULL,
    user_id          INT UNSIGNED NOT NULL,
    title            VARCHAR(180) NOT NULL,
    project_json     LONGTEXT NOT NULL,
    version          INT UNSIGNED NOT NULL DEFAULT 1,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_video_project_source_user (source_photo_id, user_id),
    FOREIGN KEY (source_photo_id) REFERENCES photos(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS video_export_jobs (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id   INT UNSIGNED NOT NULL,
    status       VARCHAR(20) NOT NULL DEFAULT 'queued',
    progress     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    output_file  VARCHAR(255) NULL,
    error        TEXT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at   DATETIME NULL,
    finished_at  DATETIME NULL,
    metadata_json TEXT NULL,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    INDEX project_id (project_id),
    FOREIGN KEY (project_id) REFERENCES video_projects(id) ON DELETE CASCADE,
    INDEX idx_video_export_status (status)
);

-- Background photo-edit jobs (bulk rotate) processed by the supervised
-- photo_edit_worker so large batches don't time out on the HTTP request.
CREATE TABLE IF NOT EXISTS photo_edit_jobs (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED NOT NULL,
    gallery_id    INT UNSIGNED NOT NULL,
    operation     VARCHAR(20) NOT NULL,
    status        VARCHAR(20) NOT NULL DEFAULT 'queued',
    progress      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    total         INT UNSIGNED NOT NULL DEFAULT 0,
    done          INT UNSIGNED NOT NULL DEFAULT 0,
    failed        INT UNSIGNED NOT NULL DEFAULT 0,
    error         TEXT NULL,
    metadata_json TEXT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at    DATETIME NULL,
    finished_at   DATETIME NULL,
    attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    INDEX idx_photo_edit_status (status),
    INDEX idx_photo_edit_gallery (gallery_id),
    CONSTRAINT fk_photo_edit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_photo_edit_gallery FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Visual site editor templates. Created here so fresh installs include the
-- table; the app seeds default rows at runtime via SiteTemplate::seedDefaults().
CREATE TABLE IF NOT EXISTS site_templates (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(255) NOT NULL,
    description TEXT NULL,
    scope       ENUM('user','admin') NOT NULL DEFAULT 'user',
    config_json MEDIUMTEXT NOT NULL,
    is_active   TINYINT(1) NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_site_templates_scope (scope)
);

-- Auto poster posting history.
CREATE TABLE IF NOT EXISTS auto_poster_log (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    platform   VARCHAR(20) NOT NULL,
    target     VARCHAR(255) NOT NULL DEFAULT '',
    status     VARCHAR(20) NOT NULL,
    message    TEXT NULL,
    user_id    INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_auto_poster_platform (platform),
    INDEX idx_auto_poster_created (created_at)
);

-- Auto Poster credentials (Reddit/X OAuth tokens) + per-platform post
-- templates, stored as JSON per key. Replaces storage/autoposter.json.
CREATE TABLE IF NOT EXISTS autoposter_settings (
    setting_key   VARCHAR(64)  NOT NULL PRIMARY KEY,
    setting_value MEDIUMTEXT   NULL,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Queue for auto-posting: holds recommended X/Reddit posts generated from
-- recent uploads, ready for the admin to review, queue, or dismiss. media_ids
-- carries the 1-4 attached files; scheduled_at sets when the autopost worker
-- publishes the row.
CREATE TABLE IF NOT EXISTS auto_poster_queue (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    platform    VARCHAR(32) NOT NULL DEFAULT 'twitter',
    photo_id    INT UNSIGNED NULL,
    gallery_id  INT UNSIGNED NULL,
    media_ids   VARCHAR(400) NULL,
    meta        TEXT NULL,
    text        MEDIUMTEXT NOT NULL,
    status      ENUM('queued','posted','failed','dismissed','skipped') NOT NULL DEFAULT 'queued',
    post_url    VARCHAR(500) NULL,
    error       VARCHAR(500) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scheduled_at DATETIME NULL,
    posted_at   DATETIME NULL,
    claimed_at  DATETIME NULL,
    claimed_by  VARCHAR(64) NULL,
    INDEX idx_apq_status (status),
    INDEX idx_apq_photo (photo_id),
    INDEX idx_apq_created (created_at),
    INDEX idx_apq_scheduled (status, scheduled_at),
    INDEX idx_apq_claim (status, claimed_at),
    FOREIGN KEY (photo_id) REFERENCES photos(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Emailer queue: one row per outgoing newsletter email, snapshotting the
-- recipient address and the rendered subject/body at enqueue time. The email
-- worker picks 'queued' rows and sends them via Mailer::sendHtml(), marking
-- each row 'sent' or 'failed'.
CREATE TABLE IF NOT EXISTS email_queue (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    audience   ENUM('subscriber','non_subscriber','notification') NOT NULL,
    kind       VARCHAR(30) NOT NULL DEFAULT 'notification',
    user_id    INT UNSIGNED NULL,
    email      VARCHAR(255) NOT NULL,
    subject    VARCHAR(255) NOT NULL,
    html_body  MEDIUMTEXT NOT NULL,
    text_body  TEXT NULL,
    status     ENUM('queued','sent','failed','skipped') NOT NULL DEFAULT 'queued',
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NULL DEFAULT NULL,
    error      VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scheduled_at DATETIME NULL DEFAULT NULL,
    sent_at    DATETIME NULL,
    INDEX idx_email_queue_status (status),
    INDEX idx_email_queue_status_id (status, id),
    INDEX idx_email_queue_due (status, scheduled_at, next_attempt_at),
    INDEX idx_email_queue_audience (audience),
    INDEX idx_email_queue_kind (kind, created_at),
    CONSTRAINT fk_email_queue_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS email_suppressions (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email      VARCHAR(255) NOT NULL,
    reason     VARCHAR(120) NOT NULL DEFAULT 'hard bounce',
    source     VARCHAR(40) NOT NULL DEFAULT 'dsn',
    detail     VARCHAR(255) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_email_suppressions_email (email),
    KEY idx_email_suppressions_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS subscription_email_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT NOT NULL,
    event_key VARCHAR(40) NOT NULL,
    email_queue_id BIGINT UNSIGNED NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sub_email_event (subscription_id, event_key),
    KEY idx_sel_event (event_key),
    KEY idx_sel_subscription (subscription_id),
    CONSTRAINT fk_sel_queue FOREIGN KEY (email_queue_id) REFERENCES email_queue(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS retention_email_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    event_key VARCHAR(40) NOT NULL,
    email_queue_id BIGINT UNSIGNED NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rel_user_event (user_id, event_key),
    KEY idx_rel_event (event_key),
    CONSTRAINT fk_rel_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_rel_queue FOREIGN KEY (email_queue_id) REFERENCES email_queue(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active) VALUES
    ('Silver', 'silver', 5.00, 'monthly', 'Full access for one month.', 1, 1, 1),
    ('Gold', 'gold', 10.00, 'monthly', 'Full access for one month.', 2, 2, 1),
    ('Platinum', 'platinum', 20.00, 'monthly', 'Full access for one month.', 3, 3, 1),
    ('Monthly', 'monthly', 9.99, 'monthly', 'Full access for one month.', 5, 1, 1),
    ('Yearly', 'yearly', 99.99, 'yearly', 'Full access for one year.', 6, 1, 1),
    ('Lifetime', 'lifetime', 249.99, 'lifetime', 'Full access forever.', 7, 1, 1)
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- No default admin user is seeded. install.sh creates the initial admin with a
-- freshly generated bcrypt password so a known credential never ships with the
-- schema. On an existing install, an admin account can be restored by setting a
-- user's role to 'admin' (admin Users page) or via SQL.

-- Daily content view counts for the admin dashboard's view-trends charts.
CREATE TABLE IF NOT EXISTS content_views (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type ENUM('gallery','photo') NOT NULL,
    entity_id   INT UNSIGNED NOT NULL,
    view_date   DATE NOT NULL,
    count       INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_content_views_type_id_date (entity_type, entity_id, view_date),
    INDEX idx_content_views_date (view_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Unique-IP page-visit tracking for the view-trends section: one row per
-- form page + IP + calendar day (INSERT IGNORE for repeated same-day IPs).
CREATE TABLE IF NOT EXISTS page_ip_visits (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    page       VARCHAR(16) NOT NULL,
    ip         VARCHAR(45) NOT NULL,
    visit_date DATE NOT NULL,
    UNIQUE KEY uq_page_ip_visits_page_ip_date (page, ip, visit_date),
    INDEX idx_page_ip_visits_date (visit_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Traffic links & attribution: admin-generated custom links (short ?c= code,
-- optionally carrying utm parcels) record where visitors come from and which
-- source signed them up.
CREATE TABLE IF NOT EXISTS traffic_links (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(64)  NOT NULL UNIQUE,
    name        VARCHAR(120) NOT NULL,
    target_path VARCHAR(255) NOT NULL DEFAULT '/signup',
    active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_traffic_links_active (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS traffic_visits (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    link_id     INT UNSIGNED NOT NULL,
    visitor_id  CHAR(32)     NOT NULL,
    ref_date    DATE         NOT NULL,
    ip          VARCHAR(45)  NULL,
    user_agent  VARCHAR(255) NULL,
    landed_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_traffic_visits (link_id, ref_date, visitor_id),
    INDEX idx_traffic_visits_date (ref_date, link_id),
    CONSTRAINT fk_traffic_visits_link FOREIGN KEY (link_id)
        REFERENCES traffic_links(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS password_resets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    token VARCHAR(64) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token (token),
    INDEX idx_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- User activity monitor: per-member login / logout / gallery-view events
-- powering the admin User Monitor tab (see UserActivity model).
CREATE TABLE IF NOT EXISTS user_activity (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED NOT NULL,
    action        VARCHAR(20) NOT NULL,
    gallery_id    INT UNSIGNED NULL,
    gallery_name  VARCHAR(255) NULL,
    ip            VARCHAR(45) NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ua_user (user_id),
    INDEX idx_ua_action (action),
    INDEX idx_ua_created (created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Chat: members chat with a self-hosted AI model (or a human operator via the
-- Android app). Eligibility is gated by a per-plan can_chat flag. ai_mode is
-- 'retrieval' (few-shot over operator replies), 'finetuned' (LoRA adapter), or
-- 'operator' (no AI; answered only by a human operator). Net state of
-- migrations 022-030.
CREATE TABLE IF NOT EXISTS chat_conversations (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    ai_mode     ENUM('retrieval','finetuned','operator') NOT NULL DEFAULT 'retrieval',
    status      ENUM('open','closed') NOT NULL DEFAULT 'open',
    member_reply_enabled TINYINT(1) NOT NULL DEFAULT 1,
    member_typing_at DATETIME NULL,
    -- The mirror of member_typing_at: the member sees "Amethyst is typing…"
    -- while the operator writes in the admin panel.
    operator_typing_at DATETIME NULL,
    last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    operator_read_through_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_chat_conv_user (user_id),
    KEY idx_chat_conv_status (status),
    CONSTRAINT fk_chat_conv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_messages (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_role     ENUM('user','model','operator') NOT NULL,
    message         TEXT NOT NULL,
    attachment_name VARCHAR(255) NULL,
    attachment_type VARCHAR(60) NULL,
    attachment_path VARCHAR(255) NULL,
    expires_at      DATETIME NULL,
    max_views       INT UNSIGNED NULL,
    view_count      INT UNSIGNED NOT NULL DEFAULT 0,
    content_refs    TEXT NULL,
    -- The message this one quotes. The quote is rendered from the row it
    -- points at, so an edited or deleted original is reflected in it.
    reply_to_id     BIGINT UNSIGNED NULL DEFAULT NULL,
    -- Set when the sender edits their own message ("edited" in the thread).
    edited_at       DATETIME NULL DEFAULT NULL,
    -- A SOFT delete: the row stays and the bubble reads "This message was
    -- deleted", so a quote and the other side's answer still make sense.
    deleted_at      DATETIME NULL DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- The operator can pin a message to keep it at hand. The thread shows
    -- pinned messages separately.
    pinned_at       DATETIME NULL DEFAULT NULL,
    KEY idx_chat_msg_conv_date (conversation_id, created_at),
    KEY idx_chat_msg_conv_id (conversation_id, id),
    KEY idx_chat_msg_pinned (conversation_id, pinned_at),
    KEY idx_chat_msg_reply (reply_to_id),
    CONSTRAINT fk_chat_msg_conv FOREIGN KEY (conversation_id)
        REFERENCES chat_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per (message, actor, emoji). There is exactly one member and one
-- operator per conversation, so the actor identifies who reacted.
CREATE TABLE IF NOT EXISTS chat_reactions (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    actor      ENUM('user', 'operator') NOT NULL,
    emoji      VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_chat_reaction (message_id, actor, emoji),
    KEY idx_chat_reaction_msg (message_id),
    CONSTRAINT fk_chat_reaction_msg FOREIGN KEY (message_id)
        REFERENCES chat_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chat site-wide settings (AI switch, default mode, daily message, fine-tuned
-- model metadata, trainer watermark) as JSON per key. Replaces
-- storage/chat.json.
CREATE TABLE IF NOT EXISTS chat_settings (
    setting_key   VARCHAR(64)  NOT NULL PRIMARY KEY,
    setting_value MEDIUMTEXT   NULL,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS live_sessions (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    stream_key  CHAR(64) NOT NULL,
    -- The publish secret. The stream key is the HLS playback path and is
    -- handed to every member, so it cannot also be the publish credential.
    publish_secret CHAR(64) NULL,
    created_by  INT UNSIGNED NOT NULL,
    status      ENUM('pending','live','ended') NOT NULL DEFAULT 'pending',
    -- The operator can pause a broadcast without ending it; NULL = not paused.
    paused_at   DATETIME NULL,
    started_at  DATETIME NULL,
    live_notified_at DATETIME NULL,
    ended_at    DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_live_status (status),
    INDEX idx_live_key (stream_key),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS live_chat_messages (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_id  BIGINT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    sender_role VARCHAR(10) NOT NULL DEFAULT 'user',
    message     VARCHAR(1000) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_live_chat_session (session_id, id),
    FOREIGN KEY (session_id) REFERENCES live_sessions(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scheduled live shows. The operator schedules one from the app and the
-- member live page shows a countdown banner until it starts. starts_at is
-- UTC: the boxes disagree about their MySQL session timezone (dev runs 6
-- hours behind UTC, prod is UTC), so every comparison uses
-- UTC_TIMESTAMP().
CREATE TABLE IF NOT EXISTS live_shows (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title       VARCHAR(160) NOT NULL,
    description VARCHAR(1000) NULL,
    starts_at   DATETIME NOT NULL,
    duration_minutes INT UNSIGNED NOT NULL DEFAULT 60,
    status      ENUM('scheduled','started','ended','cancelled') NOT NULL DEFAULT 'scheduled',
    created_by  INT UNSIGNED NOT NULL,
    started_at  DATETIME NULL,
    ended_at    DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_live_shows_status_start (status, starts_at),
    INDEX idx_live_shows_creator (created_by),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_training_pairs (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_message  TEXT NOT NULL,
    operator_reply TEXT NOT NULL,
    cleaned       TINYINT(1) NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_reply_idempotency (
    idempotency_key VARCHAR(128) NOT NULL PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chat_reply_idempotency_conversation (conversation_id),
    INDEX idx_chat_reply_idem_created (created_at),
    FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE,
    FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chat_daily_broadcasts (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message     TEXT NOT NULL,
    scheduled_at DATETIME NULL,
    status      ENUM('scheduled','sending','sent','partial','failed','cancelled') NOT NULL DEFAULT 'scheduled',
    recipients  INT UNSIGNED NOT NULL DEFAULT 0,
    sent_count  INT UNSIGNED NOT NULL DEFAULT 0,
    error       VARCHAR(500) NULL,
    created_by  INT UNSIGNED NULL,
    sent_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chat_daily_broadcasts_status (status, scheduled_at),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Per-device operator tokens: scoped, revocable, expiring device tokens for
-- the operator app. Only the SHA-256 hash is stored.
CREATE TABLE IF NOT EXISTS operator_tokens (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    label       VARCHAR(120) NOT NULL,
    token_hash  CHAR(64) NOT NULL UNIQUE,
    scopes      VARCHAR(255) NOT NULL DEFAULT 'chat',
    expires_at  DATETIME NULL,
    revoked     TINYINT(1) NOT NULL DEFAULT 0,
    last_used_at DATETIME NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_operator_tokens_revoked (revoked),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Persistent "remember me" logins: random selector:validator pair in a
-- long-lived secure cookie; only the SHA-256 validator hash is stored.
CREATE TABLE IF NOT EXISTS remember_tokens (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    selector    CHAR(32) NOT NULL UNIQUE,
    validator_hash CHAR(64) NOT NULL,
    expires_at  DATETIME NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    INDEX idx_remember_tokens_user (user_id),
    CONSTRAINT fk_remember_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Admin web analytics aggregated from the Apache combined access logs. See
-- database/migrations/053_web_stats.sql for the full design notes. Bots are
-- stored side by side with humans and nothing is ever pruned.
CREATE TABLE IF NOT EXISTS web_stats_daily (
    day DATE NOT NULL PRIMARY KEY,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    human_hits INT UNSIGNED NOT NULL DEFAULT 0,
    bot_hits INT UNSIGNED NOT NULL DEFAULT 0,
    page_views INT UNSIGNED NOT NULL DEFAULT 0,
    bot_page_views INT UNSIGNED NOT NULL DEFAULT 0,
    asset_hits INT UNSIGNED NOT NULL DEFAULT 0,
    api_hits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    visits INT UNSIGNED NOT NULL DEFAULT 0,
    visit_pages INT UNSIGNED NOT NULL DEFAULT 0,
    visit_duration BIGINT UNSIGNED NOT NULL DEFAULT 0,
    uniq_ips INT UNSIGNED NOT NULL DEFAULT 0,
    human_uniq_ips INT UNSIGNED NOT NULL DEFAULT 0,
    status_4xx INT UNSIGNED NOT NULL DEFAULT 0,
    status_5xx INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_lines INT UNSIGNED NOT NULL DEFAULT 0,
    source_files VARCHAR(255) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_hourly (
    day DATE NOT NULL,
    hour TINYINT UNSIGNED NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    human_hits INT UNSIGNED NOT NULL DEFAULT 0,
    bot_hits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    uniq_ips INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, hour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_urls (
    day DATE NOT NULL,
    url VARCHAR(255) NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    human_hits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    uniq_ips INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, url),
    KEY idx_web_stats_urls_day_hits (day, hits),
    KEY idx_web_stats_urls_url (url(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_referrers (
    day DATE NOT NULL,
    host VARCHAR(190) NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    bot_hits INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, host),
    KEY idx_web_stats_referrers_day_hits (day, hits)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_agents (
    day DATE NOT NULL,
    browser VARCHAR(48) NOT NULL,
    os VARCHAR(48) NOT NULL,
    device VARCHAR(16) NOT NULL,
    is_bot TINYINT(1) NOT NULL DEFAULT 0,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, browser, os, device, is_bot),
    KEY idx_web_stats_agents_day_hits (day, hits)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_status (
    day DATE NOT NULL,
    status SMALLINT UNSIGNED NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_filetypes (
    day DATE NOT NULL,
    ext VARCHAR(16) NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, ext)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_stats_ips (
    day DATE NOT NULL,
    ip VARCHAR(45) NOT NULL,
    is_bot TINYINT(1) NOT NULL DEFAULT 0,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    visits INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, ip, is_bot),
    KEY idx_web_stats_ips_day_hits (day, hits)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS web_visits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    day DATE NOT NULL,
    ip VARCHAR(45) NOT NULL,
    started_at DATETIME NOT NULL,
    last_seen DATETIME NOT NULL,
    duration_sec INT UNSIGNED NOT NULL DEFAULT 0,
    pages INT UNSIGNED NOT NULL DEFAULT 0,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    entry_url VARCHAR(255) NOT NULL DEFAULT '',
    exit_url VARCHAR(255) NOT NULL DEFAULT '',
    referrer VARCHAR(190) NOT NULL DEFAULT '',
    browser VARCHAR(48) NOT NULL DEFAULT '',
    os VARCHAR(48) NOT NULL DEFAULT '',
    device VARCHAR(16) NOT NULL DEFAULT '',
    is_bot TINYINT(1) NOT NULL DEFAULT 0,
    KEY idx_web_visits_day (day, is_bot),
    KEY idx_web_visits_started (started_at),
    -- The analytics page groups by the entry and the exit URL over a date
    -- range. Without these it read every row of the table.
    KEY idx_web_visits_entry_day (day, is_bot, entry_url(120)),
    KEY idx_web_visits_exit_day (day, is_bot, exit_url(120)),
    -- The quality and bounce queries read ip, duration, pages and bytes over
    -- a date range; without them they read every row of the table.
    KEY idx_web_visits_quality (day, is_bot, ip, duration_sec, pages, bytes),
    KEY idx_web_visits_entry (entry_url(191)),
    KEY idx_web_visits_exit (exit_url(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------------------------
-- Community, discovery & monetisation (Phases 1-3 of the adult-site plan).
-- --------------------------------------------------------------------------

-- Wall feed: creator posts that members read + comment on. A post may
-- reference a gallery so the wall shows a membership-gated preview grid
-- (real thumbnails above the viewer's level, blurred teasers below); the
-- auto poster publishes one of these per recommended gallery it submits.
CREATE TABLE IF NOT EXISTS wall_posts (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    body       TEXT NOT NULL,
    gallery_id INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    pinned     TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    INDEX idx_wall_posts_pin_created (pinned, created_at),
    INDEX idx_wall_posts_feed (deleted_at, pinned, created_at, id),
    INDEX idx_wall_posts_gallery (gallery_id),
    INDEX idx_wall_posts_created_by (created_by),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Where a member stopped watching: the server-side copy of the resume
-- position, so it follows them to another device.
CREATE TABLE IF NOT EXISTS media_progress (
    user_id          INT UNSIGNED NOT NULL,
    photo_id         INT UNSIGNED NOT NULL,
    position_seconds DECIMAL(10,2) NOT NULL DEFAULT 0,
    duration_seconds DECIMAL(10,2) NULL,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, photo_id),
    INDEX idx_media_progress_updated (updated_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (photo_id) REFERENCES photos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Gallery star ratings (1-5). One per user per gallery.
CREATE TABLE IF NOT EXISTS gallery_ratings (
    gallery_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    rating     TINYINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (gallery_id, user_id),
    INDEX idx_gallery_ratings_user (user_id),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Comments on galleries and wall posts (member authored, admin moderated).
CREATE TABLE IF NOT EXISTS comments (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id          INT UNSIGNED NOT NULL,
    commentable_type ENUM('gallery','wall_post','photo') NOT NULL,
    commentable_id   INT UNSIGNED NOT NULL,
    -- A reply belongs to the comment it answers.
    parent_id        INT UNSIGNED NULL,
    body             TEXT NOT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at       DATETIME NULL,
    INDEX idx_comments_entity (commentable_type, commentable_id),
    INDEX idx_comments_created (created_at),
    INDEX idx_comments_parent (parent_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT comments_parent_fk FOREIGN KEY (parent_id) REFERENCES comments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One reaction per member per comment.
CREATE TABLE IF NOT EXISTS comment_reactions (
    comment_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    reaction   VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (comment_id, user_id, reaction),
    INDEX idx_comment_reactions_comment (comment_id),
    FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- In-app notification hub (read state per user).
CREATE TABLE IF NOT EXISTS notifications (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    type       VARCHAR(40) NOT NULL,
    title      VARCHAR(255) NOT NULL,
    body       VARCHAR(255) NULL,
    url        VARCHAR(255) NOT NULL DEFAULT '',
    read_at    DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_notifications_user_read (user_id, read_at),
    INDEX idx_notifications_user_created (user_id, created_at, id),
    INDEX idx_notifications_created (created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One-off gallery unlocks sold off-site via codes the creator generates.
CREATE TABLE IF NOT EXISTS unlock_codes (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(120) NOT NULL UNIQUE,
    gallery_id  INT UNSIGNED NULL,
    amount      DECIMAL(10,2) NULL,
    max_uses    INT UNSIGNED NULL,
    used_count  INT UNSIGNED NOT NULL DEFAULT 0,
    active      TINYINT(1) NOT NULL DEFAULT 1,
    note        VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- A code that was sold survives the gallery it was sold for.
    CONSTRAINT unlock_codes_gallery_fk FOREIGN KEY (gallery_id)
        REFERENCES galleries(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One-off ledger: PPV unlocks, tips. Subscriptions stay the main ledger.
-- The append-only money ledger: every state change of a purchase appends
-- a row here. The purchases row is the CURRENT state, a projection of it.
CREATE TABLE IF NOT EXISTS purchase_events (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    purchase_id  INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NULL,
    -- created | paid | granted | refunded | chargeback | status_changed | note
    event        VARCHAR(32) NOT NULL,
    amount       DECIMAL(10,2) NULL,
    currency     CHAR(3) NULL,
    gateway      VARCHAR(40) NULL,
    gateway_ref  VARCHAR(255) NULL,
    -- Who caused it: 0 for the site, a user id for an admin.
    actor_id     INT UNSIGNED NULL,
    reason       VARCHAR(255) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_purchase_events_purchase (purchase_id, id),
    INDEX idx_purchase_events_user (user_id, id),
    INDEX idx_purchase_events_event (event, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchases (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    item_type   ENUM('gallery','tip','gift') NOT NULL,
    item_id     INT UNSIGNED NOT NULL DEFAULT 0,
    amount      DECIMAL(10,2) NOT NULL DEFAULT 0,
    currency    CHAR(3) NOT NULL DEFAULT 'USD',
    gateway     VARCHAR(40) NOT NULL DEFAULT 'offline',
    gateway_ref VARCHAR(255) NULL,
    payment_processor_id INT UNSIGNED NULL DEFAULT NULL,
    -- The idempotency key for a one-off charge: the same key means the same
    -- purchase, so a double-click cannot charge twice.
    idempotency_key VARCHAR(80) NULL,
    note        TEXT NULL,
    -- disputed = a chargeback in flight: it grants nothing and it is not
    -- revenue until the processor decides it (see 099_purchase_disputes.sql).
    status      ENUM('pending','paid','granted','refunded','disputed') NOT NULL DEFAULT 'paid',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_purchases_idempotency (idempotency_key),
    INDEX idx_purchases_user (user_id, created_at),
    INDEX idx_purchases_item (item_type, item_id),
    INDEX idx_purchases_status (status),
    INDEX idx_purchases_user_item (user_id, item_type, item_id, status),
    -- One row per (gateway, reference, user, item): a multi-use unlock code
    -- can be redeemed by several members, but one member cannot redeem the
    -- same code for the same gallery twice.
    UNIQUE KEY uq_purchases_gateway_ref (gateway, gateway_ref, user_id, item_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Taxonomy tags for galleries.
CREATE TABLE IF NOT EXISTS tags (
    id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    slug VARCHAR(80) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS tag_gallery (
    tag_id     INT UNSIGNED NOT NULL,
    gallery_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (tag_id, gallery_id),
    INDEX idx_tag_gallery_gallery (gallery_id),
    FOREIGN KEY (tag_id)     REFERENCES tags(id)     ON DELETE CASCADE,
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- AI category suggestions: one queued/running/done/error job per gallery
-- (the failure surface - a failed run has no category to attach to) plus the
-- pending proposals an admin accepts or dismisses.
CREATE TABLE IF NOT EXISTS gallery_category_jobs (
    gallery_id  INT UNSIGNED PRIMARY KEY,
    status      VARCHAR(12) NOT NULL DEFAULT 'queued',
    engine      VARCHAR(16) NOT NULL DEFAULT '',
    error       TEXT NULL,
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cat_jobs_status (status, updated_at),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS gallery_category_suggestions (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gallery_id  INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    confidence  DECIMAL(5,4) NULL DEFAULT NULL,
    status      VARCHAR(12)  NOT NULL DEFAULT 'pending',
    engine      VARCHAR(16)  NOT NULL DEFAULT '',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at  DATETIME NULL,
    decided_by  INT UNSIGNED NULL,
    -- 'model' (the vision model) or 'retrieved' (the editor's vocabulary for
    -- similar galleries).
    source      VARCHAR(16)  NOT NULL DEFAULT 'model',
    UNIQUE KEY uq_suggestion_gallery_category (gallery_id, category_id),
    INDEX idx_suggestions_status (status),
    INDEX idx_suggestions_gallery (gallery_id),
    FOREIGN KEY (gallery_id)  REFERENCES galleries(id)  ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE,
    FOREIGN KEY (decided_by)  REFERENCES users(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
-- What the editor did to the proposals: kept, removed or added a category.
-- The categorizer reads this to learn the editor's vocabulary and taste.
CREATE TABLE IF NOT EXISTS gallery_category_feedback (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gallery_id  INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    verdict     VARCHAR(10)  NOT NULL,
    source      VARCHAR(16)  NOT NULL DEFAULT 'suggestion',
    confidence  DECIMAL(5,4) NULL DEFAULT NULL,
    -- How often the editor kept, took off or added this category here: the
    -- counters are what the score is made of.
    the_kept    INT UNSIGNED NOT NULL DEFAULT 0,
    the_removed INT UNSIGNED NOT NULL DEFAULT 0,
    the_added   INT UNSIGNED NOT NULL DEFAULT 0,
    decided_by  INT UNSIGNED NULL DEFAULT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cat_feedback (gallery_id, category_id),
    INDEX idx_cat_feedback_category (category_id),
    INDEX idx_cat_feedback_verdict (verdict),
    FOREIGN KEY (gallery_id)  REFERENCES galleries(id)  ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE,
    FOREIGN KEY (decided_by)  REFERENCES users(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;


-- AI gallery descriptions: the same job/proposal shape as categories, but
-- one text per gallery; accept (optionally edited) writes galleries.description.
CREATE TABLE IF NOT EXISTS gallery_description_jobs (
    gallery_id  INT UNSIGNED PRIMARY KEY,
    status      VARCHAR(12) NOT NULL DEFAULT 'queued',
    engine      VARCHAR(16) NOT NULL DEFAULT '',
    error       TEXT NULL,
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_desc_jobs_status (status, updated_at),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS gallery_description_suggestions (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gallery_id  INT UNSIGNED NOT NULL,
    description TEXT NOT NULL,
    status      VARCHAR(12)  NOT NULL DEFAULT 'pending',
    engine      VARCHAR(16)  NOT NULL DEFAULT '',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at  DATETIME NULL,
    decided_by  INT UNSIGNED NULL,
    INDEX idx_desc_suggestions_status (status),
    INDEX idx_desc_suggestions_gallery (gallery_id, status),
    FOREIGN KEY (gallery_id) REFERENCES galleries(id) ON DELETE CASCADE,
    FOREIGN KEY (decided_by) REFERENCES users(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;


-- Chat questionnaires: structured multi-question forms sent to all active registered users.
CREATE TABLE IF NOT EXISTS chat_questionnaires (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title            VARCHAR(200) NOT NULL,
    intro            TEXT NULL,
    status           ENUM('draft','scheduled','sending','sent','partial','failed','cancelled') NOT NULL DEFAULT 'draft',
    allow_replies    TINYINT(1) NOT NULL DEFAULT 1,
    scheduled_at     DATETIME NULL,
    sent_at          DATETIME NULL,
    recipients       INT UNSIGNED NOT NULL DEFAULT 0,
    notified_count   INT UNSIGNED NOT NULL DEFAULT 0,
    answered_count   INT UNSIGNED NOT NULL DEFAULT 0,
    created_by       INT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_chat_questionnaires_status (status, scheduled_at),
    INDEX idx_chat_questionnaires_created (created_at),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_questionnaire_questions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    questionnaire_id BIGINT UNSIGNED NOT NULL,
    position        INT UNSIGNED NOT NULL DEFAULT 0,
    prompt          TEXT NOT NULL,
    qtype           ENUM('text','choice','multichoice','rating','number') NOT NULL DEFAULT 'text',
    options         JSON NULL,
    required        TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_chat_q_questions_qid (questionnaire_id, position),
    FOREIGN KEY (questionnaire_id) REFERENCES chat_questionnaires(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_questionnaire_answers (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    questionnaire_id BIGINT UNSIGNED NOT NULL,
    question_id     BIGINT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    answer          TEXT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_chat_q_answer_qq_user (question_id, user_id),
    INDEX idx_chat_q_answers_qid_user (questionnaire_id, user_id),
    FOREIGN KEY (questionnaire_id) REFERENCES chat_questionnaires(id) ON DELETE CASCADE,
    FOREIGN KEY (question_id) REFERENCES chat_questionnaire_questions(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Background AI chat replies (chat_ai_async): one row per member message the
-- worker must answer. UNIQUE user_message_id keeps enqueueing idempotent.
CREATE TABLE IF NOT EXISTS chat_ai_jobs (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    user_message_id BIGINT UNSIGNED NOT NULL,
    message         TEXT NOT NULL,
    ai_mode         VARCHAR(20) NOT NULL,
    user_level      INT NULL,
    status          ENUM('queued', 'running', 'done', 'error') NOT NULL DEFAULT 'queued',
    attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    error           VARCHAR(500) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_chat_ai_jobs_message (user_message_id),
    KEY idx_chat_ai_jobs_status (status, updated_at),
    CONSTRAINT fk_chat_ai_jobs_conv FOREIGN KEY (conversation_id)
        REFERENCES chat_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Video chapters (migration 068): scene-detected chapter markers per video,
-- rendered as seek-bar ticks + a clickable list in the player. Derived data:
-- the chapters worker rewrites them when missing or when the source changed.
CREATE TABLE IF NOT EXISTS video_chapters (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    photo_id      INT UNSIGNED NOT NULL,
    position      INT UNSIGNED NOT NULL DEFAULT 0,
    start_seconds DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    title         VARCHAR(120) NOT NULL DEFAULT '',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_chapter_start (photo_id, start_seconds),
    INDEX idx_chapters_photo (photo_id, position),
    FOREIGN KEY (photo_id) REFERENCES photos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin access assignments (migration 092). Both tables store only the
-- DIFFERENCE from the Auth::PERMISSIONS default map: granted = 1 adds a
-- permission beyond the default, granted = 0 takes one away, and no row means
-- the default applies. Auth::mayHold() re-checks the super-admin-only and
-- admin-and-above locks when the rows are read, so a hand-edited row cannot
-- grant mail_admin, manage_roles, system_ops or manage_admins to a role that
-- must not hold them.
CREATE TABLE IF NOT EXISTS admin_role_permissions (
    role       VARCHAR(32)  NOT NULL,
    permission VARCHAR(64)  NOT NULL,
    granted    TINYINT(1)   NOT NULL DEFAULT 1,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (role, permission)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_user_permissions (
    user_id    INT UNSIGNED NOT NULL,
    permission VARCHAR(64)  NOT NULL,
    granted    TINYINT(1)   NOT NULL DEFAULT 1,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, permission),
    CONSTRAINT fk_admin_user_permissions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A member's refund request: exactly one of purchase_id / subscription_id is
-- set. A purchase holds the processor's transaction id, so an approval can
-- refund the money; a subscription stores the SUBSCRIPTION id rather than
-- each monthly charge, so an approval records the decision and the money is
-- refunded in the processor. Only 'open' can be decided.
CREATE TABLE IF NOT EXISTS refund_requests (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    purchase_id     BIGINT UNSIGNED NULL DEFAULT NULL,
    subscription_id INT UNSIGNED NULL DEFAULT NULL,
    reason          VARCHAR(1000) NOT NULL,
    status          ENUM('open', 'approved', 'denied', 'withdrawn') NOT NULL DEFAULT 'open',
    admin_note      VARCHAR(1000) NULL DEFAULT NULL,
    decided_by      INT UNSIGNED NULL DEFAULT NULL,
    decided_at      DATETIME NULL DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_refund_status (status, created_at),
    INDEX idx_refund_user (user_id, created_at),
    INDEX idx_refund_purchase (purchase_id),
    INDEX idx_refund_subscription (subscription_id),
    FOREIGN KEY (user_id)     REFERENCES users(id)     ON DELETE CASCADE,
    FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
    FOREIGN KEY (decided_by)  REFERENCES users(id)     ON DELETE SET NULL
    -- No FK on subscription_id on purpose: installations differ on whether
    -- subscriptions.id is INT or INT UNSIGNED. Subscription::delete() cleans
    -- the requests up instead.
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Usability funnel: one append-only row per product event (search, paywall,
-- video start/finish, chat). Deliberately without foreign keys so an event
-- survives the deletion of the member it came from.
CREATE TABLE IF NOT EXISTS funnel_events (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(40) NOT NULL,
    user_id    INT UNSIGNED NULL DEFAULT NULL,
    meta       VARCHAR(255) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_funnel_name_date (name, created_at),
    INDEX idx_funnel_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Event-driven background jobs (migration 107). Enqueued by uploads, live
-- recording imports and admin actions; consumed by bin/jobs_worker.php.
CREATE TABLE IF NOT EXISTS background_jobs (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_type     VARCHAR(40) NOT NULL,
    dedupe_key   VARCHAR(190) NULL DEFAULT NULL,
    payload_json TEXT NULL,
    status       ENUM('queued', 'running', 'done', 'error') NOT NULL DEFAULT 'queued',
    priority     TINYINT UNSIGNED NOT NULL DEFAULT 5,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at   DATETIME NULL,
    finished_at  DATETIME NULL,
    error        VARCHAR(500) NULL,
    result_json  TEXT NULL,
    worker       VARCHAR(80) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_background_jobs_dedupe (job_type, dedupe_key),
    KEY idx_background_jobs_claim (status, priority, available_at, id),
    KEY idx_background_jobs_type (job_type, status),
    KEY idx_background_jobs_finished (finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Re-enable the foreign-key checks at the very end, so every table in
-- this file is created with them off (several tables reference tables that
-- are defined later, and the import order must not matter).
SET FOREIGN_KEY_CHECKS = 1;
