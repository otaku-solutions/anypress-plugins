<?php

namespace AnyPressClient\Moving;

/**
 * Who bought each course, in FluentCRM: the course switch's buyer part, run when FluentCRM is active and the source has
 * paid orders.
 *
 * Every buyer whose order wasn't fully refunded gets the course's "Bought: <course>" tag, so FluentCRM segments,
 * emails and automations can tell owners from people who only browsed. Buyers who aren't FluentCRM contacts yet are
 * added through FluentCRM's PHP API as transactional contacts, since a buyer hasn't signed up for marketing email.
 * Tags go on with FluentCRM's own switch for imports (FLUENTCRM_DISABLE_TAG_LIST_EVENTS, as its WP-CLI importers use),
 * so a "tag applied" automation doesn't start for past buyers.
 *
 * Everything made is recorded in $state['crm'] as it goes, so undo takes out exactly that, even after a failure.
 */
class CourseBuyers
{
    public static function fluentcrm_active(): bool
    {
        return defined('FLUENTCRM') && function_exists('FluentCrmApi') && class_exists('FluentCrm\App\Models\Subscriber');
    }

    /**
     * Buyers to tag: user id => source course ids they kept (an order not fully refunded).
     *
     * @param array $sales   The source's sales() (see CourseSource).
     * @param array $courses Source course id => anything, the courses that came across.
     * @return array<int, int[]>
     */
    public static function buyers(array $sales, array $courses): array
    {
        $out = [];
        foreach ($sales['orders'] as $order) {
            if ((int) $order['total'] - (int) $order['refunded'] <= 0 || !get_userdata((int) $order['user_id'])) {
                continue;
            }
            foreach ($order['items'] as $item) {
                if (isset($courses[$item['course']])) {
                    $out[(int) $order['user_id']][] = (int) $item['course'];
                }
            }
        }

        return array_map(fn ($ids) => array_values(array_unique($ids)), $out);
    }

    /** The line for the check, or none. */
    public static function warnings(array $sales, array $courses): array
    {
        $buyers = self::buyers($sales, $courses);
        if (!$buyers) {
            return [];
        }
        if (!self::fluentcrm_active()) {
            return [__('FluentCRM isn\'t active, so buyers aren\'t tagged. Turn FluentCRM on before you switch to tag each buyer with the course they bought; once the switch has run, undo it and switch again to add the tags.', 'anypress-client')];
        }

        return [sprintf(
            /* translators: %d: a number of buyers. */
            _n(
                '%d buyer is tagged "Bought: <course>" in FluentCRM, without starting tag automations. A buyer who isn\'t a contact yet is added as a transactional contact; an automation set to start when a contact is created (FluentCRM Pro) starts for them, so pause it first if it shouldn\'t.',
                '%d buyers are tagged "Bought: <course>" in FluentCRM, without starting tag automations. Buyers who aren\'t contacts yet are added as transactional contacts; an automation set to start when a contact is created (FluentCRM Pro) starts for them, so pause it first if it shouldn\'t.',
                count($buyers),
                'anypress-client'
            ),
            count($buyers)
        )];
    }

    /** The tag title for a course. */
    public static function tag_title(string $course): string
    {
        /* translators: %s: a course title. */
        return sprintf(__('Bought: %s', 'anypress-client'), $course);
    }

    /**
     * Tags each buyer.
     *
     * @param array    $buyers  User id => source course ids (see buyers()).
     * @param array    $titles  Source course id => course title.
     * @param array    $state   The switch's state; $state['crm'] records what was made.
     * @param callable $save    Saves the state.
     * @return int[] User ids of the buyers tagged. A buyer FluentCRM can't make a contact for (no email) isn't.
     */
    public static function tag(array $buyers, array $titles, array &$state, callable $save): array
    {
        $done = [];
        $state['crm'] = ['tags' => [], 'contacts' => [], 'tagged' => []];
        if (!defined('FLUENTCRM_DISABLE_TAG_LIST_EVENTS')) {
            define('FLUENTCRM_DISABLE_TAG_LIST_EVENTS', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- FluentCRM's own switch for imports.
        }
        $tags = [];
        foreach ($buyers as $user_id => $courses) {
            $user = get_userdata((int) $user_id);
            if (!$user) {
                continue;
            }
            $ids = [];
            foreach ($courses as $course) {
                if (!isset($titles[$course])) {
                    continue;
                }
                if (!isset($tags[$course])) {
                    $tags[$course] = self::tag_id(self::tag_title((string) $titles[$course]), $state, $save);
                }
                if ($tags[$course]) {
                    $ids[] = $tags[$course];
                }
            }
            if (!$ids) {
                continue;
            }
            $contact = \FluentCrm\App\Models\Subscriber::where('email', $user->user_email)->first();
            if (!$contact) {
                $contact = FluentCrmApi('contacts')->createOrUpdate(['email' => $user->user_email, 'first_name' => $user->first_name, 'last_name' => $user->last_name, 'user_id' => (int) $user_id, 'status' => 'transactional', 'source' => 'Course move'], false, false);
                if (!$contact) {
                    continue;
                }
                $state['crm']['contacts'][] = (int) $contact->id;
                $save();
            } else {
                $had = array_map('intval', $contact->tags->pluck('id')->toArray());
                $new = array_values(array_diff($ids, $had));
                if ($new) {
                    $state['crm']['tagged'][(int) $contact->id] = $new;
                    $save();
                }
            }
            $contact->attachTags($ids);
            $done[] = (int) $user_id;
        }

        $save();

        return $done;
    }

    /** The tag with this title, made (and recorded) when there is none. */
    private static function tag_id(string $title, array &$state, callable $save): int
    {
        $tag = \FluentCrm\App\Models\Tag::where('title', $title)->first();
        if ($tag) {
            return (int) $tag->id;
        }
        $made = FluentCrmApi('tags')->importBulk([['title' => $title, 'slug' => sanitize_title($title)]]);
        $id = (int) (($made[0] ?? null)->id ?? 0);
        if ($id) {
            $state['crm']['tags'][] = $id;
            $save();
        }

        return $id;
    }

    /**
     * Takes out what tag() made: contacts it added, its tags on contacts that were there, and tags it made.
     *
     * @return array{contacts: int, tags: int}
     */
    public static function remove(array $crm, bool $dry_run): array
    {
        if (!self::fluentcrm_active()) {
            if (!empty($crm['contacts']) || !empty($crm['tags']) || !empty($crm['tagged'])) {
                throw new \RuntimeException(esc_html__('FluentCRM isn\'t active, so the buyers\' tags and contacts this switch added can\'t be taken out. Turn FluentCRM on, then undo again.', 'anypress-client'));
            }

            return ['contacts' => 0, 'tags' => 0];
        }
        $contacts = array_values(array_filter(array_map('intval', (array) ($crm['contacts'] ?? [])), fn ($id) => (bool) \FluentCrm\App\Models\Subscriber::find($id)));
        $tags = array_values(array_filter(array_map('intval', (array) ($crm['tags'] ?? [])), fn ($id) => (bool) \FluentCrm\App\Models\Tag::find($id)));
        if ($dry_run) {
            return ['contacts' => count($contacts), 'tags' => count($tags)];
        }
        if (!defined('FLUENTCRM_DISABLE_TAG_LIST_EVENTS')) {
            define('FLUENTCRM_DISABLE_TAG_LIST_EVENTS', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- FluentCRM's own switch for imports.
        }
        if ($contacts) {
            \FluentCrm\App\Services\Helper::deleteContacts($contacts);
        }
        foreach ((array) ($crm['tagged'] ?? []) as $id => $added) {
            $contact = \FluentCrm\App\Models\Subscriber::find((int) $id);
            if ($contact) {
                $contact->detachTags(array_map('intval', (array) $added));
            }
        }
        foreach ($tags as $id) {
            $tag = \FluentCrm\App\Models\Tag::find($id);
            if ($tag) {
                $tag->delete();
                do_action('fluent_crm/tag_deleted', $id);
            }
        }

        return ['contacts' => count($contacts), 'tags' => count($tags)];
    }
}
