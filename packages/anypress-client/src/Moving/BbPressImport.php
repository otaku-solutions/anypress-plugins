<?php

namespace AnyPressClient\Moving;

use FluentCommunity\App\Models\Comment;
use FluentCommunity\App\Models\Feed;
use FluentCommunity\App\Models\Reaction;
use FluentCommunity\App\Models\Space;
use FluentCommunity\App\Models\SpaceGroup;
use FluentCommunity\App\Models\SpaceUserPivot;
use FluentCommunity\App\Models\Term;
use FluentCommunity\App\Models\User;
use FluentCommunity\Modules\Migrations\Helpers\BPMigratorHelper;

/**
 * bbPress forums into FluentCommunity, read from what bbPress keeps in WordPress itself (forums, topics and replies are
 * posts, its settings post meta), so it works with bbPress switched off. Categories become space groups, forums become
 * spaces with their privacy, moderators, subscribers and everyone who posted in them, topics become posts (sticky and
 * closed ones stay so), replies become comments, topic tags become topics, and favourites become bookmarks. Everyone
 * keeps their WordPress user, so posts and comments keep their author and date. FluentCommunity's own models write it,
 * as its BuddyPress importer does. bbPress's data isn't changed.
 */
class BbPressImport extends NativeImport
{
    /** FluentCommunity's tables (without the prefix) whose new rows undo removes by id range. */
    private const RANGES = [
        'members' => 'fcom_space_user',
        'posts' => 'fcom_posts',
        'comments' => 'fcom_post_comments',
        'reactions' => 'fcom_post_reactions',
    ];
    private const NOT_COURSE = "type NOT IN ('course_section', 'course_lesson')";
    /** bbPress's forum visibility (its post status) => FluentCommunity's space privacy. */
    private const PRIVACY = ['publish' => 'public', 'private' => 'private', 'hidden' => 'secret'];
    /** Topics that are live in bbPress: open or closed (bbPress's own "closed" status). */
    private const TOPIC_STATUSES = ['publish', 'closed'];

    private int $stand_ins = 0;

    public function key(): string
    {
        return 'bbpress';
    }

    public function target_name(): string
    {
        return 'FluentCommunity';
    }

    protected function target_file(): string
    {
        return 'fluent-community/fluent-community.php';
    }

    protected function target_version(): string
    {
        return defined('FLUENT_COMMUNITY_PLUGIN_VERSION') && class_exists(BPMigratorHelper::class) ? (string) FLUENT_COMMUNITY_PLUGIN_VERSION : '';
    }

    /** Whether the site holds bbPress forums, with bbPress on or off. */
    public static function present(): bool
    {
        return (bool) self::posts('forum', array_keys(self::PRIVACY), ['fields' => 'ids', 'posts_per_page' => 1]);
    }

    protected function sources(): array
    {
        $found = self::present();
        $counts = [];
        if ($found) {
            $forums = array_filter(self::forums(), fn ($forum) => !self::is_category($forum));
            $topics = self::topics(array_keys($forums));
            $counts = [
                'forums' => count($forums),
                'topics' => count($topics),
                'replies' => count(self::replies(array_keys($topics))),
            ];
        }

        return ['bbpress' => ['name' => 'bbPress', 'found' => $found, 'counts' => $counts]];
    }

    protected function target_counts(): array
    {
        return [
            'spaces' => self::count('fcom_spaces', "type = 'community'"),
            'posts' => self::count('fcom_posts', self::NOT_COURSE),
            'comments' => self::count('fcom_post_comments'),
        ];
    }

    protected function target_blocker(array $counts): string
    {
        return '';
    }

    protected function target_warnings(): array
    {
        $warnings = [];
        $left = self::posts('topic', ['pending', 'spam', 'trash'], ['fields' => 'ids']);
        $left_replies = self::posts('reply', ['pending', 'spam', 'trash'], ['fields' => 'ids']);
        if ($left || $left_replies) {
            $warnings[] = sprintf(
                /* translators: 1: a number of topics, 2: a number of replies. */
                __('%1$d topics and %2$d replies are pending, spam or in the trash in bbPress: only published ones come across. Approve the pending ones in bbPress first if they should.', 'anypress-client'),
                count($left),
                count($left_replies)
            );
        }
        if (self::count('fcom_spaces', "type = 'community'")) {
            $warnings[] = __('FluentCommunity already has spaces. The forums come in as new spaces next to them; nothing already there is changed.', 'anypress-client');
        }

        return $warnings;
    }

    protected function import(string $source, array $before): array
    {
        $state = $this->state();
        $added = ['from' => [], 'groups' => [], 'spaces' => [], 'topics' => [], 'skipped' => 0, 'fixed' => []];
        foreach (self::RANGES as $key => $table) {
            $added['from'][$key] = self::max_id($table);
        }
        $added['profiles_before'] = self::profile_ids();
        $save = function () use (&$added, $state) {
            update_option($this->option(), array_merge($state, $added), false);
        };
        $save();
        $this->stand_ins = 0;

        $forums = self::forums();
        $groups = [];
        $serial = 1;
        foreach ($forums as $id => $forum) {
            if (!self::is_category($forum)) {
                continue;
            }
            $made = SpaceGroup::create([
                'title' => sanitize_text_field($forum->post_title),
                'slug' => self::space_slug('fcom_spaces', $forum->post_name ?: $forum->post_title, 'group'),
                'serial' => $serial++,
                'settings' => [],
            ]);
            $groups[$id] = (int) $made->id;
            $added['groups'][] = (int) $made->id;
        }
        $save();

        $spaces = [];
        $serials = [];
        foreach ($forums as $id => $forum) {
            if (self::is_category($forum)) {
                continue;
            }
            $parent = $groups[self::category_of($forum, $forums)] ?? null;
            $serials[$parent ?? 0] = ($serials[$parent ?? 0] ?? 0) + 1;
            $made = Space::create([
                'title' => sanitize_text_field($forum->post_title),
                'slug' => self::space_slug('fcom_spaces', $forum->post_name ?: $forum->post_title, 'space'),
                'privacy' => self::PRIVACY[$forum->post_status] ?? 'public',
                'description' => sanitize_textarea_field(wp_strip_all_tags($forum->post_content)),
                // A closed bbPress forum takes no new topics: only its moderators and admins post there.
                'settings' => ['restricted_post_only' => get_post_meta($id, '_bbp_status', true) === 'closed' ? 'yes' : 'no'],
                'parent_id' => $parent,
                'serial' => $serials[$parent ?? 0],
            ]);
            $spaces[$id] = $made;
            $added['spaces'][] = (int) $made->id;
        }
        $save();

        $topics = self::topics(array_keys($spaces));
        $replies = self::replies(array_keys($topics));
        $terms = $this->import_tags($topics, $spaces, $added);
        $save();

        $members = [];
        $super = array_map('intval', (array) get_option('_bbp_super_sticky_topics', []));
        $feeds = [];
        foreach ($spaces as $forum_id => $space) {
            $sticky = array_merge($super, array_map('intval', (array) get_post_meta($forum_id, '_bbp_sticky_topics', true)));
            $people = array_merge(self::users_of($forum_id, '_bbp_moderator_id'), self::users_of($forum_id, '_bbp_subscription'));
            foreach ($topics as $topic_id => $topic) {
                if ((int) $topic->post_parent !== $forum_id) {
                    continue;
                }
                $feed = $this->import_topic($topic, $space, in_array($topic_id, $sticky, true), $terms[$topic_id] ?? []);
                if (!$feed) {
                    $added['skipped']++;
                    continue;
                }
                $feeds[$topic_id] = $feed;
                $people[] = (int) $topic->post_author;
                foreach (array_filter(self::users_of($topic_id, '_bbp_favorite'), 'get_userdata') as $user) {
                    Reaction::create(['user_id' => $user, 'object_id' => $feed->id, 'object_type' => 'feed', 'type' => 'bookmark']);
                }
            }
            foreach ($replies as $reply) {
                if (isset($feeds[(int) $reply->post_parent]) && (int) $feeds[(int) $reply->post_parent]->space_id === (int) $space->id) {
                    $people[] = (int) $reply->post_author;
                }
            }
            $moderators = self::users_of($forum_id, '_bbp_moderator_id');
            foreach (array_unique(array_filter($people)) as $user) {
                if (!get_userdata($user) || self::blocked($user) || SpaceUserPivot::where('space_id', $space->id)->where('user_id', $user)->exists()) {
                    continue;
                }
                SpaceUserPivot::create(['space_id' => $space->id, 'user_id' => $user, 'role' => in_array($user, $moderators, true) ? 'moderator' : 'member', 'status' => 'active']);
                $members[$user] = true;
            }
            $save();
        }

        $added['skipped'] += $this->import_replies($replies, $feeds);
        foreach ($feeds as $feed) {
            $feed->recountStats();
        }
        foreach (array_keys($members) as $user_id) {
            $user = User::find($user_id);
            if ($user) {
                $user->syncXProfile();
            }
        }

        if ($this->stand_ins) {
            /* translators: %d: a number of topics and replies. */
            $added['fixed'][] = sprintf(_n('%d topic or reply posted without an account (a guest) is shown as yours, with the guest\'s name at the top.', '%d topics and replies posted without an account (guests) are shown as yours, with the guest\'s name at the top.', $this->stand_ins, 'anypress-client'), $this->stand_ins);
        }
        $blocked = array_filter(array_unique(array_map(fn ($post) => (int) $post->post_author, array_merge($topics, $replies))), [self::class, 'blocked']);
        if ($blocked) {
            /* translators: %d: a number of members. */
            $added['fixed'][] = sprintf(_n('%d member blocked in bbPress keeps their posts but wasn\'t made a space member.', '%d members blocked in bbPress keep their posts but weren\'t made space members.', count($blocked), 'anypress-client'), count($blocked));
        }
        $added['upto'] = [];
        foreach (self::RANGES as $key => $table) {
            $added['upto'][$key] = self::max_id($table);
        }

        return $added;
    }

    /**
     * Topic tags become FluentCommunity topics, each offered in the spaces whose topics use it.
     *
     * @param \WP_Post[] $topics bbPress topic id => topic.
     * @param Space[]    $spaces bbPress forum id => the new space.
     * @return array bbPress topic id => its FluentCommunity topic ids.
     */
    private function import_tags(array $topics, array $spaces, array &$added): array
    {
        self::tag_taxonomy();
        $made = [];
        $by_topic = [];
        $by_space = [];
        foreach ($topics as $topic_id => $topic) {
            $tags = wp_get_object_terms($topic_id, 'topic-tag');
            if (is_wp_error($tags)) {
                continue;
            }
            foreach ($tags as $tag) {
                if (!isset($made[$tag->term_id])) {
                    $term = Term::create([
                        'taxonomy_name' => 'post_topic',
                        'title' => sanitize_text_field($tag->name),
                        'slug' => self::space_slug('fcom_terms', $tag->slug ?: $tag->name, 'topic'),
                    ]);
                    $made[$tag->term_id] = (int) $term->id;
                    $added['topics'][] = (int) $term->id;
                }
                $by_topic[$topic_id][] = $made[$tag->term_id];
                $by_space[(int) $topic->post_parent][$made[$tag->term_id]] = true;
            }
        }
        foreach ($by_space as $forum_id => $ids) {
            if (isset($spaces[$forum_id])) {
                $spaces[$forum_id]->syncTopics(array_keys($ids));
            }
        }

        return $by_topic;
    }

    private function import_topic(\WP_Post $topic, Space $space, bool $sticky, array $terms): ?Feed
    {
        $html = $this->html($topic);
        $title = sanitize_text_field($topic->post_title);
        if ($html === '' && $title === '') {
            return null;
        }
        $meta = ['bbpress_topic_id' => (int) $topic->ID];
        if ($topic->post_status === 'closed') {
            // FluentCommunity's own switch for a post that takes no more comments.
            $meta['comments_disabled'] = 'yes';
        }
        $feed = new Feed();
        $feed->fill([
            'user_id' => $this->author($topic),
            'title' => $title,
            'message' => BPMigratorHelper::toMarkdown($html),
            'message_rendered' => $html,
            'type' => 'text',
            'content_type' => 'text',
            'privacy' => 'public',
            'status' => 'published',
            'space_id' => $space->id,
            'is_sticky' => $sticky ? 1 : 0,
            'meta' => $meta,
        ]);
        $feed->created_at = $topic->post_date;
        $feed->updated_at = $topic->post_modified ?: $topic->post_date;
        $feed->save();
        if ($terms) {
            $feed->terms()->attach(array_values(array_unique($terms)));
        }

        return $feed;
    }

    /**
     * Replies become comments. FluentCommunity shows one level of replies, so a reply to a reply (bbPress's threaded
     * replies) goes under the reply it belongs to, as FluentCommunity's BuddyPress importer does. Returns how many were
     * skipped.
     *
     * @param \WP_Post[] $replies bbPress reply id => reply, oldest first.
     * @param Feed[]     $feeds   bbPress topic id => the new post.
     */
    private function import_replies(array $replies, array $feeds): int
    {
        $made = [];
        $skipped = 0;
        foreach ($replies as $id => $reply) {
            $feed = $feeds[(int) $reply->post_parent] ?? null;
            $html = $this->html($reply);
            if (!$feed || $html === '') {
                $skipped++;
                continue;
            }
            $top = $id;
            for ($guard = 0; $guard < 50; $guard++) {
                $to = (int) get_post_meta($top, '_bbp_reply_to', true);
                if (!$to || !isset($replies[$to])) {
                    break;
                }
                $top = $to;
            }
            $row = new Comment();
            $row->fill(array_filter([
                'user_id' => $this->author($reply),
                'post_id' => $feed->id,
                'parent_id' => $top !== $id ? ($made[$top] ?? null) : null,
                'message' => BPMigratorHelper::toMarkdown($html),
                'message_rendered' => $html,
                'type' => 'comment',
                'status' => 'published',
            ], fn ($value) => $value !== null));
            $row->created_at = $reply->post_date;
            $row->updated_at = $reply->post_modified ?: $reply->post_date;
            $row->save();
            $made[$id] = (int) $row->id;
        }

        return $skipped;
    }

    /** The topic's or reply's author, or for a guest post the person running the switch. */
    private function author(\WP_Post $post): int
    {
        if ((int) $post->post_author && get_userdata((int) $post->post_author)) {
            return (int) $post->post_author;
        }
        $this->stand_ins++;

        return get_current_user_id();
    }

    /** A topic's or reply's text as bbPress shows it (paragraphs), made safe; a guest's name goes on top. */
    private function html(\WP_Post $post): string
    {
        $html = trim(wpautop(wp_kses_post($post->post_content)));
        $guest = (int) $post->post_author ? '' : sanitize_text_field((string) get_post_meta($post->ID, '_bbp_anonymous_name', true));
        if ($guest !== '' && $html !== '') {
            /* translators: %s: a guest's name. */
            $html = '<p><em>' . esc_html(sprintf(__('Posted by %s', 'anypress-client'), $guest)) . '</em></p>' . $html;
        }

        return $html;
    }

    /** Every live forum and category, by id, parents before children. */
    private static function forums(): array
    {
        $forums = [];
        foreach (self::posts('forum', array_keys(self::PRIVACY), ['orderby' => ['menu_order' => 'ASC', 'ID' => 'ASC']]) as $forum) {
            $forums[(int) $forum->ID] = $forum;
        }

        return $forums;
    }

    private static function is_category(\WP_Post $forum): bool
    {
        return get_post_meta($forum->ID, '_bbp_forum_type', true) === 'category';
    }

    /** The nearest category above a forum, or 0. */
    private static function category_of(\WP_Post $forum, array $forums): int
    {
        $parent = (int) $forum->post_parent;
        for ($guard = 0; $parent && $guard < 50; $guard++) {
            if (!isset($forums[$parent])) {
                return 0;
            }
            if (self::is_category($forums[$parent])) {
                return $parent;
            }
            $parent = (int) $forums[$parent]->post_parent;
        }

        return 0;
    }

    /** The live topics in these forums, by id, oldest first. */
    private static function topics(array $forum_ids): array
    {
        if (!$forum_ids) {
            return [];
        }
        $topics = [];
        foreach (self::posts('topic', self::TOPIC_STATUSES, ['post_parent__in' => $forum_ids]) as $topic) {
            $topics[(int) $topic->ID] = $topic;
        }

        return $topics;
    }

    /** The published replies to these topics, by id, oldest first. */
    private static function replies(array $topic_ids): array
    {
        $replies = [];
        foreach (array_chunk($topic_ids, 500) as $chunk) {
            foreach (self::posts('reply', ['publish'], ['post_parent__in' => $chunk]) as $reply) {
                $replies[(int) $reply->ID] = $reply;
            }
        }
        ksort($replies);

        return $replies;
    }

    /**
     * Posts of one of bbPress's post types, through WordPress's own query. WordPress queries a type by name whether it
     * is registered or not, but only registered statuses: with bbPress off its "closed", "spam" and "hidden" statuses
     * are registered here as internal ones (never shown anywhere), as bbPress itself registers them.
     */
    private static function posts(string $type, array $statuses, array $args = []): array
    {
        foreach ($statuses as $status) {
            if (!get_post_status_object($status)) {
                register_post_status($status, ['internal' => true, 'exclude_from_search' => true]);
            }
        }

        return get_posts($args + [
            'post_type' => $type,
            'post_status' => $statuses,
            'posts_per_page' => -1,
            'orderby' => ['post_date' => 'ASC', 'ID' => 'ASC'],
            'suppress_filters' => true,
        ]);
    }

    /** The users bbPress lists on a forum or topic under one of its keys (moderators, subscribers, favourites). */
    private static function users_of(int $object_id, string $key): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) get_post_meta($object_id, $key)))));
    }

    /** Whether bbPress blocked this member (its "Blocked" forum role). */
    private static function blocked(int $user_id): bool
    {
        $user = get_userdata($user_id);

        return $user && !empty($user->caps['bbp_blocked']);
    }

    /** bbPress's topic tags, readable with bbPress switched off. */
    private static function tag_taxonomy(): void
    {
        if (!taxonomy_exists('topic-tag')) {
            register_taxonomy('topic-tag', 'topic', ['public' => false, 'rewrite' => false, 'query_var' => false]);
        }
    }

    protected function compare_keys(): array
    {
        return ['forums' => 'spaces', 'topics' => 'posts', 'replies' => 'comments'];
    }

    protected function remove(array $state, bool $dry_run): array
    {
        $from = (array) ($state['from'] ?? []);
        $upto = (array) ($state['upto'] ?? []);
        $removed = [];
        $first_post = (int) ($from['posts'] ?? 0);
        $last_post = (int) ($upto['posts'] ?? self::max_id('fcom_posts'));
        if (!$dry_run && $last_post > $first_post) {
            // The posts' topics: FluentCommunity keeps them in a table with no model of its own, so through its query builder.
            fluentCommunityApp('db')->table('fcom_term_feed')->where('post_id', '>', $first_post)->where('post_id', '<=', $last_post)->delete();
        }
        foreach (self::RANGES as $key => $table) {
            $removed[$key] = self::delete_range($table, (int) ($from[$key] ?? 0), (int) ($upto[$key] ?? self::max_id($table)), $dry_run, 'id', $key === 'posts' ? self::NOT_COURSE : '');
        }
        $spaces = array_map('intval', (array) ($state['spaces'] ?? []));
        $removed['spaces'] = self::delete_in('fcom_spaces', 'id', $spaces, $dry_run, "type = 'community'");
        $removed['groups'] = self::delete_in('fcom_spaces', 'id', (array) ($state['groups'] ?? []), $dry_run, "type = 'space_group'");
        if ($spaces && !$dry_run) {
            self::rows('fcom_meta', "object_type = 'term_space_relation'")->whereIn('meta_key', array_map('strval', $spaces))->delete();
        }
        $removed['topics'] = self::delete_in('fcom_terms', 'id', (array) ($state['topics'] ?? []), $dry_run, "taxonomy_name = 'post_topic'");
        if (isset($state['profiles_before'])) {
            $made = array_diff(self::profile_ids(), array_map('intval', (array) $state['profiles_before']));
            $removed['profiles'] = self::delete_in('fcom_xprofile', 'user_id', $made, $dry_run);
        }
        if (!$dry_run) {
            wp_cache_delete('fluent_community_post_topics', 'fluent_community');
        }

        return $removed;
    }

    protected function lost(string $source): array
    {
        return [
            __('Topic subscriptions and bbPress\'s reply emails: FluentCommunity tells people about replies to posts they wrote or commented on in its own way, and members choose their own email settings there.', 'anypress-client'),
            __('Pending, spam and trashed topics and replies, edit history and revision logs.', 'anypress-client'),
            __('Site-wide forum roles (Keymaster, Moderator, Participant): per-forum moderators come across as space moderators; set FluentCommunity\'s own community moderators again.', 'anypress-client'),
            __('Files attached with a bbPress attachments add-on (the links stay in the text), signatures and other add-on data.', 'anypress-client'),
            __('bbPress\'s shortcodes, widgets and forum pages: point menus at the FluentCommunity portal instead.', 'anypress-client'),
        ];
    }
}
