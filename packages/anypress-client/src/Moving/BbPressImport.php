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
    private const NOT_COURSE = "type NOT IN ('course_section', 'course_lesson')";
    /** bbPress's forum visibility (its post status) => FluentCommunity's space privacy. */
    private const PRIVACY = ['publish' => 'public', 'private' => 'private', 'hidden' => 'secret'];
    /** FluentCommunity's privacy levels, least to most closed. */
    private const CLOSED = ['public' => 0, 'private' => 1, 'secret' => 2];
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
        // Undo works from what this run made (its space groups, spaces, topics and profiles) and what sits in those
        // spaces, never from id ranges, so nothing written elsewhere in FluentCommunity meanwhile is touched. Each is
        // saved as soon as it exists, so a run that stops half way can still be undone.
        // 'since' is when the run began: moved topics and replies keep their bbPress dates, so anything in the moved
        // spaces dated from then on was written in FluentCommunity afterwards, and undo leaves it alone (see remove()).
        $added = ['groups' => [], 'spaces' => [], 'topics' => [], 'profiles' => [], 'skipped' => 0, 'fixed' => [], 'since' => current_time('mysql')];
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
            $save();
        }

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
                'privacy' => self::privacy($forum, $forums),
                'description' => sanitize_textarea_field(wp_strip_all_tags($forum->post_content)),
                // A closed bbPress forum, or one in a closed category, takes no new topics: only its moderators and
                // admins post there.
                'settings' => ['restricted_post_only' => self::closed($forum, $forums) ? 'yes' : 'no'],
                'parent_id' => $parent,
                'serial' => $serials[$parent ?? 0],
            ]);
            $spaces[$id] = $made;
            $added['spaces'][] = (int) $made->id;
            $save();
        }

        $topics = self::topics(array_keys($spaces));
        $replies = self::replies(array_keys($topics));
        $terms = $this->import_tags($topics, $spaces, $added, $save);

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
                // Checked right before the sync, so a profile the member made meanwhile stays theirs.
                $had = self::rows('fcom_xprofile')->where('user_id', $user_id)->exists();
                $user->syncXProfile();
                if (!$had) {
                    $added['profiles'][] = (int) $user_id;
                    $save();
                }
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

        return $added;
    }

    /**
     * Topic tags become FluentCommunity topics, each offered in the spaces whose topics use it.
     *
     * @param \WP_Post[] $topics bbPress topic id => topic.
     * @param Space[]    $spaces bbPress forum id => the new space.
     * @param callable   $save   Saves $added, after each topic made.
     * @return array bbPress topic id => its FluentCommunity topic ids.
     */
    private function import_tags(array $topics, array $spaces, array &$added, callable $save): array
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
                    $save();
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
        $tops = [];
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
                'message' => BPMigratorHelper::toMarkdown($html),
                'message_rendered' => $html,
                'type' => 'comment',
                'status' => 'published',
            ], fn ($value) => $value !== null));
            $row->created_at = $reply->post_date;
            $row->updated_at = $reply->post_modified ?: $reply->post_date;
            $row->save();
            $made[$id] = $row;
            $tops[$id] = $top;
        }
        // Parents are set once every comment exists: a reply can point at a reply with a higher id (an edited one).
        foreach ($tops as $id => $top) {
            if ($top !== $id && isset($made[$top])) {
                $made[$id]->parent_id = $made[$top]->id;
                $made[$id]->save();
            }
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
        foreach (array_slice(self::with_ancestors($forum, $forums), 1) as $above) {
            if (self::is_category($above)) {
                return (int) $above->ID;
            }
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
        ]);
    }

    /**
     * The users bbPress lists on a forum or topic under one of its keys (moderators, subscribers, favourites), from
     * wherever its engagements setting keeps them: post meta (bbPress 2.6's own), a comma list in each user's options
     * (sites upgraded from 2.5 may keep that) or terms. Read without bbPress's functions, so with bbPress off too.
     */
    private static function users_of(int $object_id, string $key): array
    {
        $strategy = (string) get_option('_bbp_engagements_strategy', 'meta');
        if ($strategy === 'user') {
            $ids = [];
            foreach (self::user_lists($key, $object_id) as $user_id => $objects) {
                if (in_array($object_id, $objects, true)) {
                    $ids[] = $user_id;
                }
            }
        } elseif ($strategy === 'term') {
            $taxonomy = $key . '_post';
            if (!taxonomy_exists($taxonomy)) {
                register_taxonomy($taxonomy, 'user', ['public' => false, 'rewrite' => false, 'query_var' => false]);
            }
            $names = wp_get_object_terms($object_id, $taxonomy, ['fields' => 'names']);
            $ids = is_wp_error($names) ? [] : array_map(fn ($name) => preg_match('/_user_id_(\d+)$/', $name, $m) ? (int) $m[1] : 0, $names);
        } else {
            $ids = array_map('intval', (array) get_post_meta($object_id, $key));
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * bbPress 2.5's way: each user's option holds a comma list of ids (favourites, topic subscriptions, forum
     * subscriptions, or "<key>s"). Read once per key.
     *
     * @return array<int, int[]> user id => the forum or topic ids in their list.
     */
    private static function user_lists(string $key, int $object_id): array
    {
        static $lists = [];
        if ($key === '_bbp_favorite') {
            $option = '_bbp_favorites';
        } elseif ($key === '_bbp_subscription') {
            $option = get_post_type($object_id) === 'forum' ? '_bbp_forum_subscriptions' : '_bbp_subscriptions';
        } else {
            $option = $key . 's';
        }
        if (!isset($lists[$option])) {
            $lists[$option] = [];
            // Each user's own option, read through WordPress's user cache (no query on the option's value).
            foreach (get_users(['fields' => 'ID']) as $user_id) {
                $list = (string) get_user_option($option, (int) $user_id);
                if ($list !== '') {
                    $lists[$option][(int) $user_id] = array_map('intval', array_filter(explode(',', $list)));
                }
            }
        }

        return $lists[$option];
    }

    /** A forum's privacy: its own, or a private or hidden forum or category above it, whichever is most closed. */
    private static function privacy(\WP_Post $forum, array $forums): string
    {
        $privacy = 'public';
        foreach (self::with_ancestors($forum, $forums) as $item) {
            $own = self::PRIVACY[$item->post_status] ?? 'public';
            if (self::CLOSED[$own] > self::CLOSED[$privacy]) {
                $privacy = $own;
            }
        }

        return $privacy;
    }

    /** Whether a forum, or a forum or category above it, is closed to new topics. */
    private static function closed(\WP_Post $forum, array $forums): bool
    {
        foreach (self::with_ancestors($forum, $forums) as $item) {
            if (get_post_meta($item->ID, '_bbp_status', true) === 'closed') {
                return true;
            }
        }

        return false;
    }

    /** @return \WP_Post[] The forum, then each live forum and category above it. */
    private static function with_ancestors(\WP_Post $forum, array $forums): array
    {
        $chain = [$forum];
        $seen = [(int) $forum->ID => true];
        $parent = (int) $forum->post_parent;
        // The whole chain, however deep; a loop in post_parent ends it.
        while ($parent && isset($forums[$parent]) && !isset($seen[$parent])) {
            $seen[$parent] = true;
            $chain[] = $forums[$parent];
            $parent = (int) $forums[$parent]->post_parent;
        }

        return $chain;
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
        // Only what this run made: its spaces with everything in them, its space groups, topics and profiles.
        $spaces = array_map('intval', (array) ($state['spaces'] ?? []));
        $posts = [];
        $comments = [];
        if ($spaces && self::table_exists('fcom_posts')) {
            $posts = array_map('intval', self::rows('fcom_posts', self::NOT_COURSE)->whereIn('space_id', $spaces)->pluck('id')->all());
        }
        if ($posts) {
            foreach (array_chunk($posts, 500) as $chunk) {
                $comments = array_merge($comments, array_map('intval', self::rows('fcom_post_comments')->whereIn('post_id', $chunk)->pluck('id')->all()));
            }
        }
        $this->refuse_if_written_since($state, $posts);
        $removed = [];
        $removed['members'] = self::delete_in('fcom_space_user', 'space_id', $spaces, $dry_run);
        $removed['reactions'] = self::delete_in('fcom_post_reactions', 'object_id', $posts, $dry_run, "object_type = 'feed'")
            + self::delete_in('fcom_post_reactions', 'object_id', $comments, $dry_run, "object_type = 'comment'");
        $removed['comments'] = self::delete_in('fcom_post_comments', 'id', $comments, $dry_run);
        if (!$dry_run) {
            // The posts' topics: FluentCommunity keeps them in a table with no model of its own, so through its query builder.
            foreach (array_chunk($posts, 500) as $chunk) {
                fluentCommunityApp('db')->table('fcom_term_feed')->whereIn('post_id', $chunk)->delete();
            }
        }
        $removed['posts'] = self::delete_in('fcom_posts', 'id', $posts, $dry_run);
        $removed['spaces'] = self::delete_in('fcom_spaces', 'id', $spaces, $dry_run, "type = 'community'");
        $removed['groups'] = self::delete_in('fcom_spaces', 'id', (array) ($state['groups'] ?? []), $dry_run, "type = 'space_group'");
        if ($spaces && !$dry_run) {
            self::rows('fcom_meta', "object_type = 'term_space_relation'")->whereIn('meta_key', array_map('strval', $spaces))->delete();
        }
        $removed['topics'] = self::delete_in('fcom_terms', 'id', (array) ($state['topics'] ?? []), $dry_run, "taxonomy_name = 'post_topic'");
        $removed['profiles'] = self::delete_in('fcom_xprofile', 'user_id', (array) ($state['profiles'] ?? []), $dry_run);
        if (!$dry_run) {
            wp_cache_delete('fluent_community_post_topics', 'fluent_community');
        }

        return $removed;
    }

    /**
     * Stops undo before anything is deleted when the moved spaces hold posts or comments the switch didn't make: taking
     * the spaces out would take those with them. Moved topics carry their bbPress topic id, and moved topics and
     * replies keep their bbPress dates, so a post without the id, or anything dated from the run's start on, is new.
     *
     * @param array<string,mixed> $state The undo record.
     * @param int[]               $posts The posts in the moved spaces.
     */
    private function refuse_if_written_since(array $state, array $posts): void
    {
        $since = (string) ($state['since'] ?? '');
        if (!$posts) {
            return;
        }
        $new = 0;
        foreach (array_chunk($posts, 500) as $chunk) {
            // A post the switch made carries its bbPress topic id; one without it was written here or moved in later.
            $new += self::rows('fcom_posts')->whereIn('id', $chunk)->where(function ($query) use ($since) {
                $query->where('created_at', '>=', $since)->orWhereNull('meta')->orWhere('meta', 'not like', '%bbpress_topic_id%');
            })->count();
            $new += self::rows('fcom_post_comments')->whereIn('post_id', $chunk)->where('created_at', '>=', $since)->count();
        }
        if ($new > 0) {
            throw new \RuntimeException(esc_html(sprintf(
                /* translators: %d: number of posts and comments */
                _n(
                    'Undo was stopped: %d post or comment was written in the moved spaces after the switch, and undo would delete it with the spaces. Move it to another space or delete it in FluentCommunity first, then undo again.',
                    'Undo was stopped: %d posts and comments were written in the moved spaces after the switch, and undo would delete them with the spaces. Move them to another space or delete them in FluentCommunity first, then undo again.',
                    $new,
                    'anypress-client'
                ),
                $new
            )));
        }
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
