<?php

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its LifterLMS order. The one
 * place an order changes for a payment: the webhook, the student's return,
 * the page's back link and the scheduled check all come here with the
 * session as Orboni shows it now, so the order follows the payment whatever
 * arrives first, twice or out of order.
 *
 * - complete + paid → a succeeded transaction: LifterLMS completes the
 *   order, enrols the student and sends its receipt;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the merchant's review (held) → the order stays Pending, with a note;
 * - expired with nothing paid → a note; the order stays Pending, and the
 *   student pays it again from the course's checkout, which takes it up;
 * - money that paid it left the chain → its transaction Failed, so LifterLMS
 *   fails the order and takes the enrolment away: the webhook says it
 *   (`payment_reversed`), and so does the session (`review_reason`), in case
 *   that was lost. Paid in full again → the transaction Succeeded, and the
 *   order is completed again. Nothing else takes a paid order back;
 * - cancelled, by an admin or another plugin → its pages that can still be
 *   paid, late payments included, are closed at Orboni; never one money is
 *   on its way to, which a note names instead.
 *
 * LifterLMS completes an order and enrols its student in steps, each only on
 * a change of status, and any of them can fail. {@see META_STEP} keeps how
 * far the order got, so a later call does what is left and reads it back,
 * and an order that got there is left to the site's admins.
 *
 * The notes are the order's, for the site's admins; the student hears only
 * LifterLMS's own emails.
 */
class Orboni_LLMS_Orders
{
    /** The session the order is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the order: a student may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** The amount the current session asks, in the currency's smallest unit, and its currency. */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /** How far its payment got: PAYING, PAID, REVERSING or REVERSED_STEP. */
    public const META_STEP = '_orboni_step';

    /** The webhook events already taken, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** The random key the return and back addresses carry. */
    public const META_TOKEN = '_orboni_token';

    /** What the site's admin was emailed about, by reason: each reason once. */
    public const META_ALERTED = '_orboni_alerted';

    /** The pages the back link left open for the coin chosen on them, said once each. */
    public const META_SPARED = '_orboni_spared';

    /** The pages read held for review because money on them left the chain (`review_reason` `reversed`), for what the student is told. */
    public const META_REVERSED = '_orboni_reversed';

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_lifterlms_check_order';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order's newest pages read by a check: a student may have paid an older one. */
    private const PAGES_READ = 10;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // However it was cancelled: by an admin or another plugin.
        add_action('lifterlms_order_status_cancelled', [self::class, 'cancelled']);
        // A paid order set to another status: its screen opened before the payment and saved after, another plugin.
        add_action('transition_post_status', [self::class, 'set_back'], 20, 3);
    }

    /** The order, fresh from the database, or null. @return LLMS_Order|null */
    public static function get($order_id)
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0 || get_post_type($order_id) !== 'llms_order') {
            return null;
        }
        clean_post_cache($order_id);

        return new LLMS_Order($order_id);
    }

    /** @return mixed the meta's value, or '' */
    public static function meta($order_id, $key)
    {
        return get_post_meta((int) $order_id, $key, true);
    }

    public static function set_meta($order_id, $key, $value)
    {
        update_post_meta((int) $order_id, $key, $value);
    }

    /** @return list<string> */
    public static function sessions($order_id)
    {
        $known = self::meta($order_id, self::META_SESSIONS);

        return is_array($known) ? array_values(array_filter($known, 'is_string')) : [];
    }

    /** The order's random key for its return and back addresses, made the first time it is asked. */
    public static function token($order_id)
    {
        $token = (string) self::meta($order_id, self::META_TOKEN);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            self::set_meta($order_id, self::META_TOKEN, $token);
        }

        return $token;
    }

    /** A note on the order, which LifterLMS shows its admins. @param  LLMS_Order|int  $order */
    public static function note($order, $message)
    {
        $order = $order instanceof LLMS_Order ? $order : self::get($order);
        if ($order) {
            $order->add_note($message);
        }
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the student's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer) or `failed`. Then the session,
     *                                                        when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = 'orboni_lifterlms_lock_'.$order_id;
        if (! Orboni_LLMS_Lock::take($lock)) {
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $order = self::get($order_id);
            if (! $order) {
                return ['none', null];
            }

            $taken = self::meta($order_id, self::META_EVENTS);
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = (new Orboni_LLMS_Api(Orboni_LLMS_Settings::secret_key()))->get_session($session_id);
            if (is_wp_error($read) && Orboni_LLMS_Gateway::not_found($read)) {
                // Another key's mode, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_LLMS_Log::info(sprintf('Order %d: Orboni has no session %s.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_LLMS_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($order, $session, $event);
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_meta($order_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_LLMS_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_LLMS_Lock::release($lock);
        }
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the student never comes back, and a payment that arrives
     * up to a day after the page expired is still found.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$order_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($order_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $order_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $order_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the order's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for
     * as long as {@see keep_watching()} would read it: one read that fails
     * on day four must not end the watch, which only a read that worked
     * goes on with.
     */
    private static function check_again($order_id)
    {
        $past = time() - (int) self::meta($order_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($order_id)) {
            self::add_check($order_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the order's pages, as last read back, has money on its way (whatever the order is), or held or part paid while open while the order still waits. */
    private static function watched($order_id)
    {
        $order = self::get($order_id);
        if (! $order) {
            return false;
        }
        $waits = (string) $order->get('status') === 'llms-pending';
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', $state, 2), 2, '');
            // Money on its way, whatever the order is; held or part paid while the order waits.
            if ($payment === 'processing' || ($waits && ($payment === 'held' || ($payment === 'partially_paid' && $status === 'open')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A payment on its way, held for review, or part paid on a page still
     * open, for an order still waiting: read back again, further apart the
     * longer ago its page ended, for 14 days, so it is recorded once final
     * (or accepted in the Orboni dashboard) even when no webhook comes.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($order_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        $order = $on_its_way ? self::get($order_id) : null;
        // Money on its way is watched whatever the order is: on another page of a completed order, its loss
        // records no event at Orboni, and only a read-back can say it (its note promises one).
        if (! $order || ! self::belongs($order, $session) || ((string) $order->get('status') !== 'llms-pending' && $payment !== 'processing')) {
            return;
        }

        $since = time() - (int) ($session['expires_at'] ?? 0);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /** A scheduled read-back: every page of the order, the oldest first. */
    public static function check($order_id)
    {
        $order_id = (int) $order_id;
        if (! self::get($order_id) || Orboni_LLMS_Settings::secret_key() === '') {
            return;
        }

        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            self::sync($order_id, $id);
        }
    }

    /** Paid or taken back, with a step LifterLMS has not done yet. */
    public static function unfinished($order_id)
    {
        return in_array((string) self::meta($order_id, self::META_STEP), [self::PAYING, self::REVERSING], true);
    }

    /** @return array<string, string> by page */
    private static function states($order_id)
    {
        $kept = self::meta($order_id, self::META_STATE);
        if (is_array($kept)) {
            return $kept;
        }
        // Kept before 1.0.2: "id:status:payment_status" of the page read last.
        $parts = explode(':', (string) $kept);

        return count($parts) === 3 ? [$parts[0] => $parts[1].':'.$parts[2]] : [];
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $states = self::states($order_id);
        $states[(string) $session['id']] = self::state($session);
        self::set_meta($order_id, self::META_STATE, $states);
    }

    /**
     * Money arrived, or is on its way, on one of the order's pages (but
     * `$except`): a payment that completes the order by itself once it is
     * final. Part of the amount on a page that closed does not: the site
     * settles it.
     */
    public static function waiting($order_id, $except = '')
    {
        foreach (self::states($order_id) as $page => $state) {
            if ((string) $page === (string) $except) {
                continue;
            }
            [$status, $payment] = array_pad(explode(':', $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                return true;
            }
        }

        return false;
    }

    /** One of the order's pages closed with part of the amount paid: the student is to settle it with the site. */
    public static function part_paid_closed($order_id)
    {
        return in_array('expired:partially_paid', self::states($order_id), true);
    }

    /**
     * An order turned Cancelled (by an admin or another plugin): its pages
     * that can still be paid are closed at Orboni — the open ones, and those
     * that ran out less than a day ago, on which Orboni would still complete
     * a late payment. Money that still arrives on a closed page is held for
     * the merchant's review in the Orboni dashboard, never completed; a page
     * paid meanwhile stays paid, and the webhook or a check says so here.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. LifterLMS has cancelled the order by now, so that
     * page is left as it is, and a note names it. Nor one that cannot be read
     * just now: a note asks the merchant to look at it, and nothing tries
     * again. A page seen run out, of an order whose newest page ended over
     * LATE_HOURS ago, cannot be paid any more and is not asked about, so
     * cancelling old orders in bulk reads nothing. Each page is asked once,
     * with a short wait, inside the request that cancels: once Orboni is not
     * reached, no other page of that request is asked, and each page left
     * unread gets its note.
     *
     * @param  LLMS_Order  $order
     */
    public static function cancelled($order)
    {
        $order_id = $order instanceof LLMS_Order ? (int) $order->get('id') : 0;
        if ($order_id <= 0 || self::sessions($order_id) === [] || Orboni_LLMS_Settings::secret_key() === '') {
            return;
        }

        $api = new Orboni_LLMS_Api(Orboni_LLMS_Settings::secret_key(), true);
        $states = self::states($order_id);
        $ended = (int) self::meta($order_id, self::META_EXPIRES) < time() - self::LATE_HOURS * HOUR_IN_SECONDS;
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_LLMS_Gateway::not_found($session)) {
                    Orboni_LLMS_Log::error(sprintf('Order %d: cancelled, but session %s could not be read: %s', $order_id, $id, $session->get_error_message()));
                    self::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The order was cancelled, but its Orboni payment page %s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-lifterlms'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::belongs($order, $session)) {
                // Another site's or another order's, such as in a copy of this site's database: never closed from here.
                Orboni_LLMS_Log::error(sprintf('Order %d: cancelled, but session %s is not this order\'s, so it was not closed.', $order_id, $id));

                continue;
            }
            if (self::money_on_its_way($session)) {
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The order was cancelled, but money for it is on its way to, or has arrived on, its Orboni payment page %s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-lifterlms'),
                    $id
                ));

                continue;
            }
            if (! self::payable($session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_LLMS_Gateway::not_found($closed)) {
                    Orboni_LLMS_Log::error(sprintf('Order %d: cancelled, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    self::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The order was cancelled, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-lifterlms'),
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The order was cancelled: its Orboni payment page %s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-lifterlms'),
                    $id
                ));
            }
        }
    }

    /**
     * A paid order moved by someone else to a status that is not paid.
     * LifterLMS's order screen posts the status it was opened with and sets
     * it whenever it differs from the order's, so a screen opened while the
     * order waited and saved after Orboni completed it sets it back to
     * Pending; only a change made in that screen's request is said to be
     * one, told by the status the screen was opened with (WordPress's
     * `original_post_status`): one opened before the payment and saved with
     * the status it showed set it back; one opened before it and saved with
     * another status, or one opened on the completed order, changed it on
     * purpose; without that field either may have. Any other change
     * (another plugin, a change made on purpose) is said to be another. Nothing is changed back: a note says so, and the site's admin
     * gets one email. Not Refunded, Expired (LifterLMS's own end of access)
     * or the trash, not LifterLMS's own cancel when an admin deletes the
     * student's enrolment, and not this plugin's own change after money left
     * the chain, made while its step says so. Under the order's lock, as the
     * read-backs write what was emailed too: waited for two seconds at most,
     * then without it.
     *
     * @param  string  $new_status
     * @param  string  $old_status
     * @param  WP_Post  $post
     */
    public static function set_back($new_status, $old_status, $post)
    {
        $new_status = (string) $new_status;
        if (! $post instanceof WP_Post || $post->post_type !== 'llms_order' || (string) $old_status !== 'llms-completed'
            || in_array($new_status, ['llms-completed', 'llms-active', 'llms-refunded', 'llms-expired', 'trash'], true)) {
            return;
        }
        // LifterLMS's own cancel when an admin deletes the student's enrolment: made on purpose.
        if (doing_action('llms_user_enrollment_deleted')) {
            return;
        }
        $order_id = (int) $post->ID;
        $locked = false;
        try {
            wp_cache_delete($order_id, 'post_meta');
            $order = self::get($order_id);
            $txn = $order ? self::transaction($order) : null;
            if (! $txn || (string) self::meta($order_id, self::META_STEP) !== self::PAID || (string) $txn->get('status') !== 'llms-txn-succeeded') {
                return;
            }
            // The order's lock, so that what was emailed is not written by two requests at once; a short wait, never more.
            $lock = 'orboni_lifterlms_lock_'.$order_id;
            $locked = Orboni_LLMS_Lock::take($lock);
            for ($try = 0; ! $locked && $try < 8; $try++) {
                usleep(250000);
                $locked = Orboni_LLMS_Lock::take($lock);
            }
            $paid_by = (string) $txn->get('gateway_transaction_id');
            $label = function_exists('llms_get_order_status_name') ? llms_get_order_status_name($new_status) : $new_status;
            // The order's screen (post.php): its own request, saved. WordPress's edit form posts the
            // status the screen was opened with: one opened before the payment, saved after it, sets
            // back the status it showed; one opened on the paid order changes it on purpose.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only, to word the note; WordPress checked the screen's own nonce before saving it.
            $opened = isset($_POST['original_post_status']) ? sanitize_key(wp_unslash($_POST['original_post_status'])) : '';
            if (did_action('load-post.php') > 0 && $opened === $new_status) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its screen, opened before the payment and saved after it, has just set it back to %2$s, the status it showed. Set it back to Completed.', 'orboni-for-lifterlms'),
                    $paid_by,
                    $label
                );
            } elseif (did_action('load-post.php') > 0 && $opened !== '' && $opened !== 'llms-completed') {
                // Opened before the payment, but another status chosen on it: a change made on purpose, on a screen that did not show the payment.
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Cancelled" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen, which was opened before the payment. Check that it should not be Completed.', 'orboni-for-lifterlms'),
                    $paid_by,
                    $label
                );
            } elseif (did_action('load-post.php') > 0 && $opened === 'llms-completed') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen. Check that it should not be Completed.', 'orboni-for-lifterlms'),
                    $paid_by,
                    $label
                );
            } elseif (did_action('load-post.php') > 0) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen, which did not say what status it was opened with. If that was not meant (an order screen opened before the payment and saved after it sets back the status it showed), set it back to Completed.', 'orboni-for-lifterlms'),
                    $paid_by,
                    $label
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by another change than its screen (another plugin, or a change made on purpose). Check that it should not be Completed.', 'orboni-for-lifterlms'),
                    $paid_by,
                    $label
                );
            }
            self::note($order, $text);
            self::alert($order_id, 'set_back:'.$paid_by.':'.$new_status, $text);
        } catch (Throwable $e) {
            // A listener of WordPress's: the change itself goes on.
            Orboni_LLMS_Log::error(sprintf('Order %d: set to %s after it was paid, but that could not be noted: %s', $order_id, $new_status, $e->getMessage()));
        } finally {
            // Only when taken here: a step of this same request may hold it, and it is that step's.
            if ($locked) {
                Orboni_LLMS_Lock::release('orboni_lifterlms_lock_'.$order_id);
            }
        }
    }

    /**
     * An email to the site's admin address, once an order and reason: what
     * needs their attention, and the order's screen.
     *
     * @return bool false when that reason was mailed about before
     */
    private static function alert($order_id, $reason, $text)
    {
        $order_id = (int) $order_id;
        wp_cache_delete($order_id, 'post_meta');
        $alerted = self::meta($order_id, self::META_ALERTED);
        $alerted = is_array($alerted) ? array_values(array_filter($alerted, 'is_string')) : [];
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        self::set_meta($order_id, self::META_ALERTED, $alerted);

        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: order number */
                __('[%1$s] A crypto payment needs your attention: order #%2$s', 'orboni-for-lifterlms'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                (string) $order_id
            ), $text."\n\n".sprintf(
                /* translators: %s: the order's screen in the admin */
                __('The order: %s', 'orboni-for-lifterlms'),
                admin_url('post.php?post='.$order_id.'&action=edit')
            )."\n");
            Orboni_LLMS_Log::info(sprintf('Order %d: the site\'s admin was %s (%s).', $order_id, $sent ? 'emailed' : 'not emailed: wp_mail() failed', $reason));
        } catch (Throwable $e) {
            // Another plugin's mailer: the note on the order says it all the same.
            Orboni_LLMS_Log::error(sprintf('Order %d: the email to the site\'s admin failed: %s', $order_id, $e->getMessage()));
        }

        return true;
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago and not closed since; not one held for the
     * merchant's review, which Orboni does not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This order's session: made for it by this site. The webhook checks the
     * same before reading anything back, and a session read back is checked
     * again here.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session
     */
    public static function belongs($order, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        $order_id = (int) $order->get('id');

        return $id !== ''
            && in_array($id, self::sessions($order_id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $order_id
            && Orboni_LLMS_Settings::is_site(((array) ($session['metadata'] ?? []))['lifterlms_site'] ?? '');
    }

    /**
     * A page of this order that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the student may have sent
     * to it from an exchange; Orboni's page chooses the coin by itself when
     * it offers only one.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>|null  $session
     */
    public static function untouched($order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this order, open with nothing paid, with a coin chosen on
     * it: the student may be paying it.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>|null  $session
     */
    public static function picking($order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * A page that asks at least what the order costs now, in its currency:
     * only such a page pays it ({@see complete()}). The student is never
     * sent back to one that asks less (the order re-priced since it was
     * made), nor told that a payment on it enrols them.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session
     */
    public static function covers($order, array $session)
    {
        $currency = strtoupper((string) $order->get('currency'));

        return strtoupper((string) ($session['currency'] ?? '')) === $currency
            && (int) ($session['amount_total'] ?? 0) >= Orboni_LLMS_Settings::minor((float) $order->get_initial_price([], 'float'), $currency);
    }

    /**
     * What a Pending order waits for, as its pages were last read back, for
     * what the student is told: `moving` (on its way), `arrived` (paid in
     * full, the order being completed: its transaction is that page's, or
     * the step is paying), `held` (with the site, for its review), `part`
     * (part of it on a page still open), `reversed` (the money that paid it
     * left the chain) or `short` (a page paid in full that LifterLMS did not
     * take, as it asks less than the order costs now: it has no transaction).
     */
    public static function waits_for($order_id)
    {
        $step = (string) self::meta($order_id, self::META_STEP);
        $payments = [];
        foreach (self::states($order_id) as $page => $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            $payments[(string) $page] = $payment === 'partially_paid' ? $status.':'.$payment : $payment;
        }
        if (in_array('processing', $payments, true)) {
            return 'moving';
        }
        if ($step === self::PAYING) {
            return 'arrived';
        }
        $reversed = self::meta($order_id, self::META_REVERSED);
        foreach (is_array($reversed) ? $reversed : [] as $page) {
            if (($payments[(string) $page] ?? '') === 'held') {
                // Held because money on it left the chain: not a payment waiting for a check.
                return 'reversed';
            }
        }
        if (in_array($step, [self::REVERSING, self::REVERSED_STEP], true)) {
            return 'reversed';
        }
        if (in_array('held', $payments, true)) {
            return 'held';
        }
        $order = self::get($order_id);
        if (in_array('open:partially_paid', $payments, true)) {
            // Part of it on the current page, which no longer asks what the order costs: the rest would not pay it.
            return $order && ($payments[(string) self::meta($order_id, self::META_SESSION)] ?? '') === 'open:partially_paid' && ! self::asks_due($order) ? 'short' : 'part';
        }
        $txn = $order ? self::transaction($order) : null;
        $paid_by = $txn ? (string) $txn->get('gateway_transaction_id') : '';
        // The page that holds the order's transaction first: another page paid as well is not what the order waits for.
        if ($paid_by !== '' && ($payments[$paid_by] ?? '') === 'paid') {
            return 'arrived';
        }

        return in_array('paid', $payments, true) ? 'short' : 'moving';
    }

    /**
     * Whether the order's current page, as it was made, asks at least what
     * the order costs now (`covers()` without reading it back).
     *
     * @param  LLMS_Order  $order
     */
    public static function asks_due($order)
    {
        $currency = strtoupper((string) $order->get('currency'));
        if (preg_match('/^(\d+)([a-z]+)$/', (string) self::meta((int) $order->get('id'), self::META_AMOUNT), $priced) !== 1) {
            return false;
        }

        return strtoupper($priced[2]) === $currency && (int) $priced[1] >= Orboni_LLMS_Settings::minor((float) $order->get_initial_price([], 'float'), $currency);
    }

    /** The order's current page, part paid and still open as last read, asking what the order costs: where the rest is paid. */
    public static function rest_on_current($order_id)
    {
        $order = self::get($order_id);
        $current = (string) self::meta($order_id, self::META_SESSION);

        return $order && $current !== '' && (self::states($order_id)[$current] ?? '') === 'open:partially_paid' && self::asks_due($order);
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the student
     * comes back by it.
     */
    public static function spare($order_id, $session_id)
    {
        wp_cache_delete((int) $order_id, 'post_meta');
        $spared = self::meta($order_id, self::META_SPARED);
        $spared = is_array($spared) ? array_values(array_filter($spared, 'is_string')) : [];
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_meta($order_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * The order's transaction that an Orboni session paid, the newest one,
     * whatever became of it since (failed, refunded).
     *
     * @param  LLMS_Order  $order
     * @return LLMS_Transaction|null
     */
    public static function transaction($order)
    {
        $sessions = self::sessions((int) $order->get('id'));
        $found = $order->get_transactions(['per_page' => 50, 'status' => 'any', 'orderby' => 'ID', 'no_found_rows' => true]);
        foreach ((array) ($found['transactions'] ?? []) as $txn) {
            if ($txn instanceof LLMS_Transaction && $txn->get('payment_gateway') === Orboni_LLMS_Settings::ID && in_array((string) $txn->get('gateway_transaction_id'), $sessions, true)) {
                $txn_id = (int) $txn->get('id');
                clean_post_cache($txn_id);

                return new LLMS_Transaction($txn_id);
            }
        }

        return null;
    }

    /**
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($order, array $session, $event = '')
    {
        $order_id = (int) $order->get('id');
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order, $session)) {
            Orboni_LLMS_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));

            return;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';

        $txn = self::transaction($order);
        if ($txn) {
            self::follow($order, $txn, $session, $event);

            return;
        }

        if ((self::states($order_id)[$id] ?? '') === $state) {
            return;
        }

        $order_status = (string) $order->get('status');
        if ($order_status !== 'llms-pending') {
            // Completed another way, cancelled or failed in the admin, or trashed: not
            // changed by itself. Money that arrives anyway is said, and so is money that then goes.
            $was = array_pad(explode(':', (string) (self::states($order_id)[$id] ?? ''), 2), 2, '')[1];
            if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                self::left_alone($order, $session);
            } elseif ($payment === 'unpaid' && in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
                self::vanished($order, $session, $was);
            }
        } elseif ($paid_here) {
            if (! self::complete($order, $session)) {
                return;
            }
        } else {
            self::note_unpaid($order, $session);
        }

        self::set_state($order_id, $session);
    }

    /**
     * Money arrived for an order that is not waiting for it: a note, and one
     * email to the site's admin once it has arrived (money on its way is
     * said again when it does, or when it is gone).
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($order, array $session)
    {
        $order_status = (string) $order->get('status');
        $payment = (string) ($session['payment_status'] ?? '');
        if ($payment === 'processing') {
            // On its way, nothing arrived yet: said again once it arrives, or if it never does (read back meanwhile).
            self::note($order, sprintf(
                /* translators: 1: Orboni session id, 2: the order's status, e.g. "Cancelled" */
                __('A payment is on its way to Orboni session %1$s for this order, which is %2$s. Once it is final, or if it never arrives within two weeks of that page\'s end, a note here says so.', 'orboni-for-lifterlms'),
                (string) $session['id'],
                function_exists('llms_get_order_status_name') ? llms_get_order_status_name($order_status) : $order_status
            ));

            return;
        }
        $label = function_exists('llms_get_order_status_name') ? llms_get_order_status_name($order_status) : $order_status;
        if (($session['review_reason'] ?? '') === 'reversed') {
            // Part of what arrived left the chain: what changed, and what is left to settle; mailed again only for another amount.
            if (in_array($order_status, ['llms-completed', 'llms-active'], true)) {
                /* translators: 1: Orboni session id, 2: the amount still counted as received, with its currency */
                $text = __('Part of the money that arrived on Orboni session %1$s for this order left the chain (a reorganisation or a double spend); %2$s still counts as received. This order was completed by hand or paid another way: check that it was paid, and send back only that amount if it was.', 'orboni-for-lifterlms');
            } else {
                /* translators: 1: Orboni session id, 2: the amount still counted as received, with its currency, 3: the order's status, e.g. "Cancelled" */
                $text = __('Part of the money that arrived on Orboni session %1$s for this order, which is %3$s, left the chain (a reorganisation or a double spend); %2$s still counts as received. It was left as it is: send back only that amount, or record the payment by hand.', 'orboni-for-lifterlms');
            }
            $text = sprintf($text, (string) $session['id'], self::money($session, 'amount_received'), $label);
            self::note($order, $text);
            self::alert((int) $order->get('id'), 'left_alone:'.$session['id'].':reversed:'.self::money($session, 'amount_received'), $text);

            return;
        }
        if (in_array($order_status, ['llms-completed', 'llms-active'], true)) {
            // Completed by hand, as an admin does who has seen this money, or paid another way.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which was completed by hand or paid another way before this payment was recorded. Check whether the student also paid another way before sending anything back.', 'orboni-for-lifterlms'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } else {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Cancelled" */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which is %3$s. It was left as it is: send the money back from your wallet, or record the payment by hand.', 'orboni-for-lifterlms'),
                (string) $session['id'],
                self::money($session, 'amount_received'),
                $label
            );
            Orboni_LLMS_Log::error(sprintf('Order %d: paid on session %s while %s.', $order->get('id'), $session['id'], $order_status));
        }
        self::note($order, $text);
        self::alert((int) $order->get('id'), 'left_alone:'.$session['id'].':'.$payment, $text);
    }

    /**
     * The line for a session that has not paid the order.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($order, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($order, __('A payment is on the chain and waiting for confirmations. The order will be completed by itself once it is final.', 'orboni-for-lifterlms'));

                return;

            case 'partially_paid':
                self::note($order, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the student (send the rest back or ask for the difference); Orboni will not complete this order.', 'orboni-for-lifterlms'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the student for the rest.', 'orboni-for-lifterlms'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::note($order, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this order is completed.', 'orboni-for-lifterlms'),
                    (string) ($session['review_reason'] ?? '—')
                ));
                if (($session['review_reason'] ?? '') === 'reversed') {
                    $reversed = self::meta($order->get('id'), self::META_REVERSED);
                    $reversed = is_array($reversed) ? $reversed : [];
                    $reversed[] = (string) $session['id'];
                    self::set_meta($order->get('id'), self::META_REVERSED, array_slice(array_values(array_unique($reversed)), -self::PAGES_READ));
                }

                return;
        }

        // Judged by the page as just read: its state as last applied only says what money was on it.
        // `paid`: a page that paid less than the order came to, refused (no transaction was recorded).
        $was = array_pad(explode(':', (string) (self::states((int) $order->get('id'))[(string) $session['id']] ?? ''), 2), 2, '')[1];
        if ($payment === 'unpaid' && in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            self::vanished($order, $session, $was);

            return;
        }

        if ($status === 'expired' && $payment === 'unpaid' && (string) self::meta($order->get('id'), self::META_SESSION) === (string) $session['id']) {
            self::note($order, __('The Orboni payment page expired with nothing paid. The order stays Pending: the student can pay it again from the course\'s checkout.', 'orboni-for-lifterlms'));
        }
    }

    /**
     * Money that was on the page, on its way, held, part paid or paid short
     * of the order, that Orboni no longer shows there: it left the chain, or
     * was never confirmed (Orboni falls back to unpaid). An order that waits
     * stayed Pending all along, so the student can pay it again from the
     * course's checkout; one completed by hand or another way, or cancelled,
     * is left as it is. A note says what happened, and the site's admin gets
     * one email, before anyone completes or keeps an order for money that is
     * gone.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session  as just read: unpaid
     * @param  string  $was  its payment status as last applied
     */
    private static function vanished($order, array $session, $was)
    {
        $order_id = (int) $order->get('id');
        $id = (string) $session['id'];
        $status = (string) $order->get('status');
        if ($status === 'llms-pending') {
            $then = self::waiting($order_id, $id)
                ? __('Another of its payment pages has money on its way or arrived, which the order follows.', 'orboni-for-lifterlms')
                : __('The order waits for its payment: the student can pay it again from the course\'s checkout.', 'orboni-for-lifterlms');
        } elseif (in_array($status, ['llms-completed', 'llms-active'], true)) {
            $then = __('This order was completed by hand or paid another way: check that it was paid.', 'orboni-for-lifterlms');
        } else {
            $then = __('The order was left as it is.', 'orboni-for-lifterlms');
        }
        $said = sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-lifterlms'),
            $id
        ).' '.$then;
        self::note($order, $said);
        Orboni_LLMS_Log::error(sprintf('Order %d: the money on session %s (%s) is gone.', $order_id, $id, $was));
        // An email, before anyone completes or keeps an order for money that is gone, or after someone completed it
        // (by hand, the student enrolled, perhaps for this very money); money that was only on its way to an order
        // cancelled or otherwise not waiting for it asked for nothing.
        if (in_array($status, ['llms-pending', 'llms-completed', 'llms-active'], true) || $was !== 'processing') {
            self::alert($order_id, 'vanished:'.$id.':'.$was, $said);
        }
    }

    /**
     * Paid in full: a transaction, as LifterLMS's own gateways record one,
     * but Pending until it is all saved, and only then Succeeded.
     *
     * @param  LLMS_Order  $order
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when LifterLMS did not do a step
     */
    private static function complete($order, array $session)
    {
        $order_id = (int) $order->get('id');
        $id = (string) $session['id'];
        $currency = strtoupper((string) $order->get('currency'));
        $total = (float) $order->get_initial_price([], 'float');
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = Orboni_LLMS_Settings::minor($total, $currency);

        // The order costs more than this page asked (checked out again with another plan or coupon, the currency changed).
        if ($asked_in !== $currency || $asked < $due) {
            self::note($order, sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the order's total, with its currency */
                __('Orboni completed a payment of %1$s, but this order totals %2$s. Check it before completing the order by hand.', 'orboni-for-lifterlms'),
                Orboni_LLMS_Settings::format_minor($asked, $asked_in),
                Orboni_LLMS_Settings::format_minor($due, $currency)
            ));
            Orboni_LLMS_Log::error(sprintf('Order %d: session %s paid %d %s, the order totals %d %s.', $order_id, $id, $asked, $asked_in, $due, $currency));

            return true;
        }

        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $order->record_transaction([
            'amount' => $total,
            'source_description' => isset($payment['coin']) ? sprintf(
                /* translators: 1: coin, e.g. USDT, 2: network, e.g. TRON */
                __('%1$s on %2$s', 'orboni-for-lifterlms'),
                (string) $payment['coin'],
                self::chain($payment)
            ) : __('Crypto', 'orboni-for-lifterlms'),
            'transaction_id' => $id,
            'status' => 'llms-txn-pending',
            'payment_gateway' => Orboni_LLMS_Settings::ID,
            'payment_type' => 'single',
        ]);
        $txn = self::transaction(self::get($order_id));
        if (! $txn || (string) $txn->get('gateway_transaction_id') !== $id) {
            throw new RuntimeException('LifterLMS did not record the transaction.');
        }

        self::note($order, self::paid_note($session));
        self::reach($order_id, self::PAYING);
        self::grant($order_id, $txn, $session);

        return false;
    }

    /**
     * What is left of a paid order: the transaction Succeeded, on which
     * LifterLMS completes the order and enrols the student, then whichever
     * of these it did not do.
     *
     * @param  LLMS_Transaction  $txn
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($order_id, $txn, array $session)
    {
        if ((string) $txn->get('status') !== 'llms-txn-succeeded') {
            $txn->set('status', 'llms-txn-succeeded');
        }
        $order = self::get($order_id);
        if ((string) $order->get('status') !== 'llms-completed') {
            $order->set('status', 'llms-completed');
            $order = self::get($order_id);
        }
        if ((string) $order->get('status') === 'llms-completed' && self::to_enrol($order)) {
            $order->start_access();
            llms_enroll_student((int) $order->get('user_id'), (int) $order->get('product_id'), 'order_'.$order_id);
        }

        $order = self::get($order_id);
        $txn = self::transaction($order);
        if (! $txn || (string) $txn->get('status') !== 'llms-txn-succeeded' || (string) $order->get('status') !== 'llms-completed' || self::to_enrol($order)) {
            throw new RuntimeException('LifterLMS did not complete the paid order.');
        }

        self::settle($order_id, self::PAID, $session);
        Orboni_LLMS_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $session['id']));
    }

    /**
     * What is left of taking a paid order back: the transaction Failed, on
     * which LifterLMS fails the order and ends the enrolment this order
     * gave, then whichever of these it did not do.
     *
     * @param  LLMS_Transaction  $txn
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function take_back($order_id, $txn, array $session)
    {
        if ((string) $txn->get('status') !== 'llms-txn-failed') {
            $txn->set('status', 'llms-txn-failed');
        }
        $order = self::get($order_id);
        if ((string) $order->get('status') === 'llms-completed') {
            $order->set('status', 'llms-failed');
            $order = self::get($order_id);
        }
        if (self::to_unenrol($order)) {
            llms_unenroll_student((int) $order->get('user_id'), (int) $order->get('product_id'), 'expired', 'order_'.$order_id);
        }

        $order = self::get($order_id);
        $txn = self::transaction($order);
        if (! $txn || (string) $txn->get('status') !== 'llms-txn-failed' || (string) $order->get('status') === 'llms-completed' || self::to_unenrol($order)) {
            throw new RuntimeException('LifterLMS did not take the reversed order back.');
        }

        self::settle($order_id, self::REVERSED_STEP, $session);
    }

    /** Whether its student is still to be enrolled. @param  LLMS_Order  $order */
    private static function to_enrol($order)
    {
        $product_id = (int) $order->get('product_id');
        $user_id = (int) $order->get('user_id');

        return in_array(get_post_type($product_id), llms_get_enrollable_post_types(), true)
            && get_userdata($user_id) !== false
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LifterLMS's own, asked as it asks it.
            && apply_filters('lifterlms_enroll_student_on_order_complete', true, $order)
            && (new LLMS_Student($user_id))->get_enrollment_status($product_id, false) !== 'enrolled';
    }

    /** Whether its student still has the enrolment this order gave. @param  LLMS_Order  $order */
    private static function to_unenrol($order)
    {
        $product_id = (int) $order->get('product_id');
        $student = new LLMS_Student((int) $order->get('user_id'));

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LifterLMS's own, asked as it asks it.
        return apply_filters('llms_unenroll_on_error_order', true, $order)
            && $student->get_enrollment_status($product_id, false) === 'enrolled'
            && $student->get_enrollment_trigger($product_id) === 'order_'.(int) $order->get('id');
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($order_id, $step)
    {
        self::set_meta($order_id, self::META_STEP, $step);
        wp_cache_delete($order_id, 'post_meta');
        if ((string) self::meta($order_id, self::META_STEP) !== $step) {
            throw new RuntimeException('The order\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($order_id, $step, array $session)
    {
        self::reach($order_id, $step);
        self::set_state($order_id, $session);
        self::schedule_at($order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * How far the order's payment got. An order paid before 1.0.2 has no
     * step: its transaction shows it. Refunded by the site: no step, and
     * nothing here changes it.
     *
     * @param  LLMS_Order  $order
     * @param  LLMS_Transaction  $txn
     */
    private static function step($order, $txn)
    {
        $order_id = (int) $order->get('id');
        $step = (string) self::meta($order_id, self::META_STEP);

        switch ((string) $txn->get('status')) {
            case 'llms-txn-succeeded':
                return $step !== '' ? $step : ($order->get('status') === 'llms-pending' ? self::PAYING : self::PAID);

            case 'llms-txn-pending':
                // Taken back, its transaction is Failed: a Pending one is another page's, just recorded.
                return in_array($step, ['', self::REVERSED_STEP], true) ? self::PAYING : $step;

            case 'llms-txn-failed':
                $state = self::states($order_id)[(string) $txn->get('gateway_transaction_id')] ?? '';

                return $step !== '' ? $step : ($state !== 'complete:paid' ? self::REVERSED_STEP : '');
        }

        return '';
    }

    /**
     * An order with a transaction: the rest of a step that failed, its money
     * gone or back, and money on another page.
     *
     * @param  LLMS_Order  $order
     * @param  LLMS_Transaction  $txn  the order's transaction an Orboni session paid
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when LifterLMS did not do a step
     */
    private static function follow($order, $txn, array $session, $event)
    {
        $order_id = (int) $order->get('id');
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order_id)[$id] ?? '') !== $state;

        if ((string) $txn->get('gateway_transaction_id') === $id) {
            $step = self::step($order, $txn);
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
            $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
            $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID], true)));

            if ($step === '' || ! in_array((string) $order->get('status'), ['llms-pending', 'llms-completed', 'llms-failed'], true)) {
                // Cancelled, put on hold or refunded by an admin meanwhile: left so. Money that
                // came back, or left, is said, before anyone sends back what never came.
                if ($grant && $new) {
                    self::left_alone($order, $session);
                    self::set_state($order_id, $session);
                } elseif ($left && $new) {
                    self::note($order, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order was left as it is.', 'orboni-for-lifterlms'),
                        self::money($session, 'amount_received')
                    ));
                    self::set_state($order_id, $session);
                    Orboni_LLMS_Log::error(sprintf('Order %d: payment reversed on session %s, the order left as it is.', $order_id, $id));
                }
            } elseif ($grant) {
                if ($step !== self::PAYING) {
                    self::note($order, sprintf(
                        /* translators: %s: Orboni session id */
                        __('Orboni shows session %s paid in full again: the transaction is Succeeded and the order completed again.', 'orboni-for-lifterlms'),
                        $id
                    ));
                    self::reach($order_id, self::PAYING);
                }
                self::grant($order_id, $txn, $session);
            } elseif ($take_back) {
                if ($step !== self::REVERSING) {
                    self::note($order, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The transaction is marked Failed and the enrolment ended until the Orboni dashboard shows it paid again.', 'orboni-for-lifterlms'),
                        self::money($session, 'amount_received')
                    ));
                    Orboni_LLMS_Log::error(sprintf('Order %d: payment reversed on session %s.', $order_id, $id));
                    self::reach($order_id, self::REVERSING);
                }
                self::take_back($order_id, $txn, $session);
            }

            if ($event === self::EXTRA) {
                $text = sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this order was paid: %s received in all. Orboni does not complete an order twice; send the difference back from your wallet if the student asks.', 'orboni-for-lifterlms'),
                    self::money($session, 'amount_received')
                );
                self::note($order, $text);
                self::alert($order_id, 'extra:'.$id, $text);
            }

            return;
        }

        if ($paid_here && $new) {
            $step = self::step($order, $txn);
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && in_array((string) $order->get('status'), ['llms-pending', 'llms-failed'], true)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($order, $session)) {
                    self::set_state($order_id, $session);
                }

                return;
            }

            // Another of the order's sessions paid too.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('This order was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the student from your wallet.', 'orboni-for-lifterlms'),
                $id,
                self::money($session, 'amount_received')
            );
            self::note($order, $text);
            self::set_state($order_id, $session);
            Orboni_LLMS_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order_id, $id));
            self::alert($order_id, 'paid_twice:'.$id, $text);
        } elseif ($new) {
            self::money_elsewhere($order, $txn, $session);
        }
    }

    /**
     * Money held for review, or part of a payment, on another page of an
     * order with a transaction: a note, once a page and kind, and one email
     * when something is to be done. When the order was taken back after the
     * money that paid it left the chain, a payment in full on that page
     * completes it ({@see follow()}): part of one on a page still open is
     * said as such (the page asks for the rest, nothing is to be sent back
     * yet, no email), and held money is said to complete it once accepted.
     * Money on its way there is a note, with no email, and its state is
     * kept: once it arrives it is said again, and so it is if it never does.
     * Money said so, and then gone, is said again, with one email.
     *
     * @param  LLMS_Order  $order
     * @param  LLMS_Transaction  $txn  the order's transaction an Orboni session paid
     * @param  array<string, mixed>  $session
     */
    private static function money_elsewhere($order, $txn, array $session)
    {
        $order_id = (int) $order->get('id');
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $waits = self::step($order, $txn) === self::REVERSED_STEP && in_array((string) $order->get('status'), ['llms-pending', 'llms-failed'], true);
        $was = array_pad(explode(':', (string) (self::states($order_id)[$id] ?? ''), 2), 2, '')[1];
        // That money gone (it left the chain, or never confirmed): said, as it was said when it came.
        if ($payment === 'unpaid' && in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            $text = sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-lifterlms'),
                $id
            ).($waits ? '' : ' '.__('Nothing is to be sent back for it.', 'orboni-for-lifterlms'));
            self::note($order, $text);
            Orboni_LLMS_Log::error(sprintf('Order %d: the money on session %s (%s), besides the transaction of session %s, is gone.', $order_id, $id, $was, $txn->get('gateway_transaction_id')));
            // An email when money had arrived: money only on its way asked for nothing.
            if ($was !== 'processing') {
                self::alert($order_id, 'vanished:'.$id.':'.$was, $text);
            }
            self::set_state($order_id, $session);

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        $kind = static function ($status, $payment) use ($waits) {
            if ($payment === 'held' || $payment === 'processing') {
                return $payment;
            }
            if ($payment !== 'partially_paid') {
                return '';
            }

            return $waits ? ($status === 'open' ? 'asks' : 'closed') : 'back';
        };
        [$was_status, $was_payment] = array_pad(explode(':', (string) (self::states($order_id)[$id] ?? ''), 2), 2, '');
        $now = $kind((string) ($session['status'] ?? ''), $payment);
        if ($kind($was_status, $was_payment) !== $now) {
            if ($now === 'processing' && $waits) {
                /* translators: %s: Orboni checkout session id */
                $text = sprintf(__('A payment is on its way to Orboni payment page %s of this order, whose first payment left the chain. Once it is final, it completes this order.', 'orboni-for-lifterlms'), $id);
            } elseif ($now === 'processing') {
                /* translators: %s: Orboni checkout session id */
                $text = sprintf(__('A payment is on its way to Orboni payment page %s of this order, which is paid already. It does not pay this order: once it is final, or if it never arrives within two weeks of that page\'s end, a note here says so.', 'orboni-for-lifterlms'), $id);
            } elseif ($now === 'held' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, whose first payment left the chain: %2$s, held for your review in the Orboni dashboard. Accepted there, it completes this order.', 'orboni-for-lifterlms'),
                    $id,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is paid already: %2$s, held for your review in the Orboni dashboard. Decide there, and send it back to the student from your wallet if they paid twice.', 'orboni-for-lifterlms'),
                    $id,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'asks') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, whose first payment left the chain: %2$s of %3$s. The page asks the student for the rest, and a payment in full there completes the order: nothing is to be sent back yet.', 'orboni-for-lifterlms'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } elseif ($now === 'closed') {
                $text = sprintf(
                    /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                    __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the student (send the rest back or ask for the difference); Orboni will not complete this order.', 'orboni-for-lifterlms'),
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is paid already: %2$s of %3$s. It does not pay this order: send it back to the student from your wallet.', 'orboni-for-lifterlms'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($order, $text);
            Orboni_LLMS_Log::error(sprintf('Order %d: money %s on session %s, besides the transaction of session %s.', $order_id, $payment, $id, $txn->get('gateway_transaction_id')));
            if (! in_array($now, ['asks', 'processing'], true)) {
                self::alert($order_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($order_id, $session);
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-lifterlms') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-lifterlms') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-lifterlms'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-lifterlms'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    private static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_LLMS_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
