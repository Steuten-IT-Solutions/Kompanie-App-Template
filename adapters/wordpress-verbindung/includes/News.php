<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Beiträge dieser Webseite als Neuigkeiten der App (Nachrichten news_page und news_item): veröffentlicht, ohne Kennwort.
 *
 * Mit Polylang zeigt die Liste die deutschen Beiträge; wer die App in einer weiteren Sprache nutzt, bekommt die
 * veröffentlichte Übersetzung, sonst den deutschen Beitrag mit dem Hinweis untranslated.
 *
 * Geschrieben wird im Editor von WordPress: Wer in der App „News schreiben“ hat, bekommt über den Filter user_has_cap die
 * Rechte für Beiträge und die Mediathek, wie ein Redakteur, aber ohne Seiten und ohne ungefiltertes HTML.
 */
final class News
{
    private const CAPS = [
        'read', 'upload_files',
        'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts',
        'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'read_private_posts',
    ];
    /** Antwort der App je Konto {at, may} */
    private const META = 'kompanie_verbindung_news';
    private const FRESH = 5 * MINUTE_IN_SECONDS;
    /** Ist die App nicht erreichbar, gilt ihre letzte Antwort noch so lange. */
    private const KEEP = HOUR_IN_SECONDS;

    /** @var array<int, bool> für diesen Aufruf gemerkt */
    private static array $writers = [];
    private static bool $changed = false;

    public static function init(): void
    {
        add_filter('user_has_cap', [self::class, 'grant'], 10, 4);
        $note = static function (mixed $id): void {
            if (get_post_type((int) $id) === 'post' && !wp_is_post_revision((int) $id) && !wp_is_post_autosave((int) $id)) {
                self::$changed = true;
            }
        };
        foreach (['save_post', 'before_delete_post', 'set_object_terms'] as $hook) {
            add_action($hook, $note);
        }
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            // Beitragsbild
            add_action($hook, static function (mixed $metaId, mixed $id, mixed $key) use ($note): void {
                if ($key === '_thumbnail_id') {
                    $note($id);
                }
            }, 10, 3);
        }
        add_action('shutdown', static function (): void {
            if (self::$changed && Link::current() !== null) {
                try {
                    Link::call('news_changed', [], 5);
                } catch (\RuntimeException) {
                    // Spätestens nach zehn Minuten fragt die App von selbst.
                }
            }
        });
    }

    /**
     * @param mixed $allcaps
     * @param mixed $caps verlangte Grundrechte
     * @param mixed $args
     * @param mixed $user
     * @return mixed
     */
    public static function grant($allcaps, $caps, $args, $user)
    {
        if (!is_array($allcaps) || !is_array($caps) || !$user instanceof \WP_User || $user->ID <= 0) {
            return $allcaps;
        }
        $wanted = array_diff(array_intersect($caps, self::CAPS), array_keys(array_filter($allcaps)));
        if ($wanted !== [] && self::mayWrite((int) $user->ID)) {
            foreach ($wanted as $cap) {
                $allcaps[$cap] = true;
            }
        }
        return $allcaps;
    }

    private static function mayWrite(int $id, bool $ask = false): bool
    {
        if (!$ask && array_key_exists($id, self::$writers)) {
            return self::$writers[$id];
        }
        if (Link::current() === null) {
            return false;
        }
        self::$writers[$id] = false; // Fragt unterwegs etwas nach Rechten: nicht im Kreis laufen.
        $kept = get_user_option(self::META, $id);
        $kept = is_array($kept) ? ['at' => (int) ($kept['at'] ?? 0), 'may' => ($kept['may'] ?? false) === true] : ['at' => 0, 'may' => false];
        if (!$ask && $kept['at'] > time() - self::FRESH) {
            return self::$writers[$id] = $kept['may'];
        }
        $answer = Content::rights($id);
        if ($answer === null) {
            return self::$writers[$id] = $kept['may'] && $kept['at'] > time() - self::KEEP;
        }
        $may = ($answer['edit_news'] ?? false) === true;
        update_user_option($id, self::META, ['at' => time(), 'may' => $may]);
        return self::$writers[$id] = $may;
    }

    /** Aus der App in den Editor; das Recht wird dabei neu gefragt, damit ein eben vergebenes sofort gilt. */
    public static function openEditor(): never
    {
        $id = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id']) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification -- nur eine Weiterleitung
        $target = match (true) {
            $id === 0 => admin_url('post-new.php'),
            get_post_type($id) === 'post' => admin_url('post.php?post=' . $id . '&action=edit'),
            default => admin_url('edit.php'),
        };
        if (!is_user_logged_in()) {
            // Danach noch einmal hierher.
            $target = wp_login_url(add_query_arg([Login::QUERY => 'news'] + ($id > 0 ? ['id' => $id] : []), home_url('/')));
        } else {
            self::mayWrite(get_current_user_id(), true);
        }
        wp_safe_redirect($target);
        exit;
    }

    /**
     * @param array<mixed> $d page, per_page, locale
     * @return array{items: list<array<string, mixed>>, total_pages: int}
     */
    public static function page(array $d): array
    {
        $args = [
            'post_type' => 'post',
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => max(1, min(100, (int) ($d['per_page'] ?? 10))),
            'paged' => max(1, (int) ($d['page'] ?? 1)),
            'ignore_sticky_posts' => true,
        ];
        $german = self::germanLanguage();
        $others = $german !== null ? array_values(array_diff((array) pll_languages_list(['fields' => 'slug']), [$german])) : [];
        if ($others !== []) {
            // Polylang: die deutschen Beiträge und die ohne Sprache; die Übersetzungen kommen je Beitrag dazu. Mit eigener
            // Bedingung auf language filtert Polylang nicht selbst.
            $args['tax_query'] = [['taxonomy' => 'language', 'field' => 'slug', 'terms' => $others, 'operator' => 'NOT IN']];
        }
        $query = new \WP_Query($args);
        $items = [];
        foreach ($query->posts as $post) {
            if ($post instanceof \WP_Post) {
                [$shown, $untranslated] = self::localized($post, self::locale($d));
                $items[] = ['id' => $post->ID, 'untranslated' => $untranslated] + self::format($shown);
            }
        }
        return ['items' => $items, 'total_pages' => (int) $query->max_num_pages];
    }

    /**
     * @param array<mixed> $d id, locale
     * @return array{item: array<string, mixed>|null}
     */
    public static function item(array $d): array
    {
        $post = is_int($d['id'] ?? null) ? get_post($d['id']) : null;
        if (!self::visible($post)) {
            return ['item' => null];
        }
        [$shown, $untranslated] = self::localized($post, self::locale($d));
        $item = ['id' => $post->ID, 'untranslated' => $untranslated] + self::format($shown);
        // the_content-Filter erwarten den globalen Beitrag.
        $previous = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $shown;
        setup_postdata($shown);
        $item['content'] = apply_filters('the_content', $shown->post_content);
        $GLOBALS['post'] = $previous;
        wp_reset_postdata();
        return ['item' => $item];
    }

    /** @param array<mixed> $d */
    private static function locale(array $d): ?string
    {
        return is_string($d['locale'] ?? null) && $d['locale'] !== '' ? $d['locale'] : null;
    }

    /** @phpstan-assert-if-true \WP_Post $post */
    private static function visible(mixed $post): bool
    {
        return $post instanceof \WP_Post && $post->post_type === 'post' && $post->post_status === 'publish' && $post->post_password === '';
    }

    /** Ist Polylang aktiv, die Sprache (Kürzel) der deutschen Beiträge: de, sonst die Standardsprache; sonst null. */
    private static function germanLanguage(): ?string
    {
        if (!function_exists('pll_languages_list') || !function_exists('pll_default_language') || !function_exists('pll_get_post')) {
            return null;
        }
        $slugs = pll_languages_list(['fields' => 'slug']);
        if (is_array($slugs) && in_array('de', $slugs, true)) {
            return 'de';
        }
        $default = pll_default_language('slug');
        return is_string($default) && $default !== '' ? $default : null;
    }

    /**
     * Der Beitrag in der gewünschten Sprache, sonst er selbst; dazu, ob die Übersetzung fehlt.
     *
     * @return array{0: \WP_Post, 1: bool}
     */
    private static function localized(\WP_Post $post, ?string $locale): array
    {
        $german = self::germanLanguage();
        $target = $locale ?? $german;
        if ($german !== null && $target !== null && function_exists('pll_get_post_language')) {
            if (pll_get_post_language($post->ID, 'slug') === $target) {
                return [$post, false];
            }
            $id = pll_get_post($post->ID, $target);
            $translation = is_int($id) && $id > 0 ? get_post($id) : null;
            if (self::visible($translation)) {
                return [$translation, false];
            }
        }
        return [$post, $locale !== null];
    }

    /** @return array<string, mixed> */
    private static function format(\WP_Post $post): array
    {
        $excerpt = has_excerpt($post) ? $post->post_excerpt : wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), 40, ' …');
        return [
            'title' => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'date' => (string) get_post_time('c', true, $post),
            'excerpt' => html_entity_decode(wp_strip_all_tags($excerpt), ENT_QUOTES, 'UTF-8'),
            'image' => get_the_post_thumbnail_url($post, 'medium_large') ?: null,
            'link' => (string) get_permalink($post),
        ];
    }
}
