<?php
/*
Plugin Name: WP Microblog Node
Description: Microblogging plugin for WordPress — standalone feed + sync to aggregator.
Version: 1.1
Author: OXco Mark
*/

if (!defined('ABSPATH')) exit;

// ---- Activation: Create custom tables ----
register_activation_hook(__FILE__, 'mbnode_activate');
function mbnode_activate() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    // Posts
    $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mb_posts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED,
        content TEXT,
        image_url VARCHAR(255),
        original_post_id BIGINT UNSIGNED DEFAULT NULL,
        original_author_name VARCHAR(100) DEFAULT NULL,
        original_author_url VARCHAR(255) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        synced TINYINT(1) DEFAULT 0
    ) $charset_collate;");

    // Votes
    $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mb_votes (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id BIGINT UNSIGNED,
        user_id BIGINT UNSIGNED,
        vote_type ENUM('up','down'),
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        synced TINYINT(1) DEFAULT 0
    ) $charset_collate;");

    // Comments
    $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mb_comments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id BIGINT UNSIGNED,
        user_id BIGINT UNSIGNED,
        comment TEXT,
        parent_id BIGINT UNSIGNED DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        synced TINYINT(1) DEFAULT 0
    ) $charset_collate;");

    // Link Previews
    $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mb_post_links (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id BIGINT UNSIGNED,
        url TEXT,
        title TEXT,
        description TEXT,
        image TEXT,
        last_checked DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset_collate;");
}

// ---- Settings Page ----
add_action('admin_menu', function() {
    add_options_page('Microblog Node Settings', 'Microblog Node', 'manage_options', 'mbnode-settings', 'mbnode_settings_page');
});
function mbnode_settings_page() {
    if (isset($_POST['mbnode_save'])) {
        update_option('mbnode_agg_url', esc_url_raw($_POST['mbnode_agg_url']));
        update_option('mbnode_api_key', sanitize_text_field($_POST['mbnode_api_key']));
        echo '<div class="updated"><p>Settings saved.</p></div>';
    }
    ?>
    <div class="wrap">
        <h2>Microblog Node Settings</h2>
        <form method="post">
            <label>Aggregator API URL:</label><br>
            <input type="text" name="mbnode_agg_url" value="<?php echo esc_attr(get_option('mbnode_agg_url')); ?>" size="50"><br><br>
            <label>API Key:</label><br>
            <input type="text" name="mbnode_api_key" value="<?php echo esc_attr(get_option('mbnode_api_key')); ?>" size="30"><br><br>
            <input type="submit" name="mbnode_save" value="Save Settings" class="button button-primary">
        </form>
    </div>
    <?php
}

// ---- Shortcode: Microblog Feed ----
add_shortcode('microblog_feed', 'mbnode_feed_shortcode');
function mbnode_feed_shortcode() {
    ob_start();
    mbnode_handle_actions();
    mbnode_render_post_form();
    mbnode_render_feed();
    return ob_get_clean();
}

// ---- Handle Form Actions ----
function mbnode_handle_actions() {
    if (!is_user_logged_in()) return;
    global $wpdb, $current_user;

    // New Post
    if (isset($_POST['mbnode_new_post']) && check_admin_referer('mbnode_new_post')) {
        $content = wp_strip_all_tags($_POST['mbnode_content']);
        $img_url = '';
        if (!empty($_FILES['mbnode_image']['name'])) {
            if ( ! function_exists( 'media_handle_upload' ) ) {
                require_once( ABSPATH . 'wp-admin/includes/image.php' );
                require_once( ABSPATH . 'wp-admin/includes/file.php' );
                require_once( ABSPATH . 'wp-admin/includes/media.php' );
            }
            $uploaded = media_handle_upload('mbnode_image', 0);
            if (!is_wp_error($uploaded)) {
                $img_url = wp_get_attachment_url($uploaded);
            }
        }
        $wpdb->insert($wpdb->prefix.'mb_posts', [
            'user_id' => $current_user->ID,
            'content' => $content,
            'image_url' => $img_url,
        ]);
        $post_id = $wpdb->insert_id;

        // ---- Link preview detect & save ----
        if (preg_match('#https?://[^\s]+#i', $content, $match)) {
            $url = esc_url_raw($match[0]);
            $meta = mbnode_fetch_url_metadata($url);
            if ($meta) {
                $wpdb->insert($wpdb->prefix.'mb_post_links', [
                    'post_id' => $post_id,
                    'url' => $url,
                    'title' => $meta['title'],
                    'description' => $meta['description'],
                    'image' => $meta['image'],
                    'last_checked' => current_time('mysql'),
                ]);
            }
        }

        mbnode_sync_post($post_id);
        echo '<div class="notice notice-success">Post published!</div>';
    }

    // Retweet / Repost
    if (isset($_POST['mbnode_retweet']) && check_admin_referer('mbnode_retweet')) {
        $orig_post_id = intval($_POST['orig_post_id']);
        $orig_post = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mb_posts WHERE id = %d", $orig_post_id));
        if ($orig_post) {
            $author = get_userdata($orig_post->user_id);
            $wpdb->insert($wpdb->prefix.'mb_posts', [
                'user_id' => $current_user->ID,
                'content' => $orig_post->content,
                'image_url' => $orig_post->image_url,
                'original_post_id' => $orig_post->id,
                'original_author_name' => $author ? $author->display_name : '',
                'original_author_url' => $author ? get_author_posts_url($author->ID) : '',
            ]);
            $new_post_id = $wpdb->insert_id;
            // Copy link preview if exists
            $preview = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mb_post_links WHERE post_id = %d", $orig_post->id));
            if ($preview) {
                $wpdb->insert($wpdb->prefix.'mb_post_links', [
                    'post_id' => $new_post_id,
                    'url' => $preview->url,
                    'title' => $preview->title,
                    'description' => $preview->description,
                    'image' => $preview->image,
                    'last_checked' => $preview->last_checked,
                ]);
            }
            mbnode_sync_post($new_post_id);
            echo '<div class="notice notice-success">Reposted!</div>';
        }
    }

    // Vote
 // Voting logic: toggle and switch
if (isset($_POST['mbnode_vote']) && check_admin_referer('mbnode_vote')) {
    $post_id = intval($_POST['post_id']);
    $vote_type = ($_POST['vote_type'] === 'up') ? 'up' : 'down';
    $user_id = $current_user->ID;

    // Check if user already voted
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND user_id = %d", $post_id, $user_id
    ));

    if ($existing) {
        if ($existing->vote_type === $vote_type) {
            // Remove vote (neutral)
            $wpdb->delete($wpdb->prefix.'mb_votes', [
                'id' => $existing->id
            ]);
        } else {
            // Switch vote (update)
            $wpdb->update($wpdb->prefix.'mb_votes', [
                'vote_type' => $vote_type,
                'created_at' => current_time('mysql')
            ], [
                'id' => $existing->id
            ]);
        }
    } else {
        // Add new vote
        $wpdb->insert($wpdb->prefix.'mb_votes', [
            'post_id' => $post_id,
            'user_id' => $user_id,
            'vote_type' => $vote_type,
            'created_at' => current_time('mysql')
        ]);
    }
    mbnode_sync_vote($wpdb->insert_id);
}

    // Comment
    if (isset($_POST['mbnode_new_comment']) && check_admin_referer('mbnode_new_comment')) {
        $post_id = intval($_POST['post_id']);
        $comment = wp_strip_all_tags($_POST['mbnode_comment']);
        $parent_id = isset($_POST['parent_id']) ? intval($_POST['parent_id']) : null;
        $wpdb->insert($wpdb->prefix.'mb_comments', [
            'post_id' => $post_id,
            'user_id' => $current_user->ID,
            'comment' => $comment,
            'parent_id' => $parent_id
        ]);
        mbnode_sync_comment($wpdb->insert_id);
    }
}

// ---- Fetch URL Metadata ----
function mbnode_fetch_url_metadata($url) {
    $response = wp_remote_get($url, ['timeout' => 5]);
    if (is_wp_error($response)) return false;
    $body = wp_remote_retrieve_body($response);
    if (!$body) return false;

    $meta = [
        'title' => '',
        'description' => '',
        'image' => ''
    ];
    if (preg_match('/<meta property="og:title" content="([^"]+)"/i', $body, $m)) {
        $meta['title'] = $m[1];
    } elseif (preg_match('/<title>(.*?)<\/title>/i', $body, $m)) {
        $meta['title'] = $m[1];
    }
    if (preg_match('/<meta property="og:description" content="([^"]+)"/i', $body, $m)) {
        $meta['description'] = $m[1];
    } elseif (preg_match('/<meta name="description" content="([^"]+)"/i', $body, $m)) {
        $meta['description'] = $m[1];
    }
    if (preg_match('/<meta property="og:image" content="([^"]+)"/i', $body, $m)) {
        $meta['image'] = $m[1];
    } elseif (preg_match('/<meta name="twitter:image" content="([^"]+)"/i', $body, $m)) {
        $meta['image'] = $m[1];
    }
    foreach ($meta as $k => $v) {
        $meta[$k] = esc_html(wp_strip_all_tags($v));
    }
    return $meta;
}

// ---- Post Form ----
function mbnode_render_post_form() {
    if (!is_user_logged_in()) return;
    ?>
    <form method="post" enctype="multipart/form-data" style="margin-bottom:1.5em;">
        <?php wp_nonce_field('mbnode_new_post'); ?>
        <textarea name="mbnode_content" required placeholder="What's happening?" rows="2" style="width:98%;"></textarea>
        <input type="file" name="mbnode_image" accept="image/*">
        <button type="submit" name="mbnode_new_post" class="button">Post</button>
    </form>
    <?php
}

// ---- Feed ----
function mbnode_render_feed() {
    global $wpdb, $current_user;
    $posts = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}mb_posts ORDER BY created_at DESC LIMIT 20");
    if (!$posts) {
        echo "<p>No posts yet.</p>";
        return;
    }
    foreach ($posts as $post) {
        $author = get_userdata($post->user_id);
        echo '<div class="mbnode-post" style="border:1px solid #ddd;padding:1em;margin-bottom:1.5em;border-radius:8px;">';
        echo '<div style="font-size:0.9em;color:#555;">';
        echo '<a href="'.esc_url(get_author_posts_url($author->ID)).'" target="_blank">'.esc_html($author->display_name).'</a> · '.esc_html(date('M j, H:i', strtotime($post->created_at)));
        // Retweet/attribution display
      if (
    isset($post->original_post_id) && $post->original_post_id
    && isset($post->original_author_name) && $post->original_author_name
) {
    echo ' <span style="font-size:0.95em;color:#5577cc;">(Reposted from <a href="'.esc_url($post->original_author_url).'" target="_blank">'.esc_html($post->original_author_name).'</a>)</span>';
}

        echo '</div>';
        if ($post->image_url) echo '<div style="margin:0.5em 0;"><img src="'.esc_url($post->image_url).'" style="max-width:100%;height:auto;border-radius:4px;"></div>';
        echo '<div style="font-size:1.1em;margin-bottom:0.7em;">'.esc_html($post->content).'</div>';

        // --- Link preview (if exists) ---
        $preview = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mb_post_links WHERE post_id = %d LIMIT 1", $post->id
        ));
        if ($preview && $preview->url) {
            // Refresh if >7 days old
            if (strtotime($preview->last_checked) < strtotime('-7 days')) {
                $meta = mbnode_fetch_url_metadata($preview->url);
                if ($meta && $meta['title']) {
                    $wpdb->update($wpdb->prefix.'mb_post_links', [
                        'title' => $meta['title'],
                        'description' => $meta['description'],
                        'image' => $meta['image'],
                        'last_checked' => current_time('mysql'),
                    ], ['id' => $preview->id]);
                    $preview = (object) array_merge((array) $preview, $meta, ['last_checked' => current_time('mysql')]);
                }
            }
            ?>
            <div class="mbnode-link-preview" style="border:1px solid #ccc;border-radius:6px;padding:0.7em;margin:0.7em 0;background:#f9f9f9;display:flex;align-items:center;">
                <?php if ($preview->image): ?>
                    <div style="flex:0 0 64px;margin-right:1em;">
                        <a href="<?php echo esc_url($preview->url); ?>" target="_blank">
                            <img src="<?php echo esc_url($preview->image); ?>" alt="" style="width:64px;height:64px;object-fit:cover;border-radius:4px;">
                        </a>
                    </div>
                <?php endif; ?>
                <div>
                    <a href="<?php echo esc_url($preview->url); ?>" target="_blank" style="font-weight:600;text-decoration:none;color:#2266bb;">
                        <?php echo esc_html($preview->title); ?>
                    </a>
                    <div style="font-size:0.96em;color:#333;max-width:300px;">
                        <?php echo esc_html($preview->description); ?>
                    </div>
                    <div style="font-size:0.80em;color:#999;">
                        <?php echo esc_html(parse_url($preview->url, PHP_URL_HOST)); ?>
                    </div>
                </div>
            </div>
            <?php
        }
        // --- End link preview ---

       


        // Retweet/repost button
        if (is_user_logged_in() && $post->user_id != $current_user->ID) {
            ?>
            <form method="post" style="display:inline;">
                <?php wp_nonce_field('mbnode_retweet'); ?>
                <input type="hidden" name="orig_post_id" value="<?php echo esc_attr($post->id); ?>">
                <button type="submit" name="mbnode_retweet" value="1" class="button">Repost</button>
            </form>
            <?php
        }

        mbnode_render_comments($post->id);
        echo '</div>';
    }
}

// ---- Voting ----
function mbnode_render_vote_buttons($post_id, $current_user_id = 0) {
    global $wpdb;
    $upvotes = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND vote_type = 'up'", $post_id));
    $downvotes = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND vote_type = 'down'", $post_id));

    // Check if user already voted (disable buttons)
    $user_voted = false;
    if (is_user_logged_in() && $current_user_id) {
        $user_voted = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND user_id = %d", $post_id, $current_user_id
        ));
    }

    ?>
    <form method="post" style="display:inline;">
        <?php wp_nonce_field('mbnode_vote'); ?>
        <input type="hidden" name="post_id" value="<?php echo esc_attr($post_id); ?>">
        <button type="submit" name="mbnode_vote" value="1" class="button" name="vote_type" value="up" <?php if($user_voted) echo 'disabled'; ?>>▲</button>
        <button type="submit" name="mbnode_vote" value="1" class="button" name="vote_type" value="down" <?php if($user_voted) echo 'disabled'; ?>>▼</button>
        <input type="hidden" name="vote_type" value="up">
        <span style="margin:0 8px;"><?php echo intval($upvotes); ?> ▲ / <?php echo intval($downvotes); ?> ▼</span>
    </form>
    <?php
}

// ---- Comments ----
function mbnode_render_vote_buttons($post_id, $current_user_id = 0) {
    global $wpdb;
    $upvotes = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND vote_type = 'up'", $post_id));
    $downvotes = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND vote_type = 'down'", $post_id));
    $user_vote = false;
    if (is_user_logged_in() && $current_user_id) {
        $user_vote = $wpdb->get_var($wpdb->prepare(
            "SELECT vote_type FROM {$wpdb->prefix}mb_votes WHERE post_id = %d AND user_id = %d", $post_id, $current_user_id
        ));
    }

    // Up arrow: highlight if user_vote == 'up'
    ?>
    <form method="post" style="display:inline;">
        <?php wp_nonce_field('mbnode_vote'); ?>
        <input type="hidden" name="post_id" value="<?php echo esc_attr($post_id); ?>">
        <input type="hidden" name="vote_type" value="up">
        <button type="submit" name="mbnode_vote" value="1" class="button" style="<?php if($user_vote=='up') echo 'color:green;font-weight:bold;'; ?>">▲</button>
    </form>
    <form method="post" style="display:inline;">
        <?php wp_nonce_field('mbnode_vote'); ?>
        <input type="hidden" name="post_id" value="<?php echo esc_attr($post_id); ?>">
        <input type="hidden" name="vote_type" value="down">
        <button type="submit" name="mbnode_vote" value="1" class="button" style="<?php if($user_vote=='down') echo 'color:red;font-weight:bold;'; ?>">▼</button>
    </form>
    <span style="margin:0 8px;"><?php echo intval($upvotes); ?> ▲ / <?php echo intval($downvotes); ?> ▼</span>
    <?php
}
    // New root comment form
    if ($parent_id === null && is_user_logged_in()) {
        ?>
        <form method="post" style="margin-top:1em;">
            <?php wp_nonce_field('mbnode_new_comment'); ?>
            <input type="hidden" name="post_id" value="<?php echo esc_attr($post_id); ?>">
            <input type="text" name="mbnode_comment" placeholder="Add a comment..." style="width:75%;">
            <button type="submit" name="mbnode_new_comment" value="1" class="button">Comment</button>
        </form>
        <?php
    }
}

// ---- Sync functions (API stub, to aggregator) ----
function mbnode_sync_post($post_id) { /* TODO: Send post to aggregator API */ }
function mbnode_sync_vote($vote_id) { /* TODO: Send vote to aggregator API */ }
function mbnode_sync_comment($comment_id) { /* TODO: Send comment to aggregator API */ }
