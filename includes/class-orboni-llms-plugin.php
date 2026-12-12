<?php

defined('ABSPATH') || exit;

/**
 * The gateway in LifterLMS: registered among its payment gateways, the two
 * addresses Orboni's payment page sends the student back to, the line on the
 * student's order page, and the notices on the gateway's settings.
 */
class Orboni_LLMS_Plugin
{
    /** The query argument of the return and back addresses. */
    public const ACTION_ARG = 'orboni-lifterlms';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    public static function register()
    {
        add_filter('lifterlms_payment_gateways', [self::class, 'add_gateway']);
        add_action('template_redirect', [self::class, 'on_return'], 1);
        add_action('lifterlms_before_view_order_table', [self::class, 'order_page_line']);
        add_action('admin_notices', [self::class, 'settings_notices']);

        Orboni_LLMS_Orders::register();
        Orboni_LLMS_Webhook::register();
    }

    /** @param  list<string>  $gateways */
    public static function add_gateway($gateways)
    {
        $gateways[] = Orboni_LLMS_Gateway::class;

        return $gateways;
    }

    /**
     * Where Orboni's payment page sends the student: `return` once paid,
     * `cancel` by its back link; with the page's id.
     */
    public static function return_url($order_id, $action, $session = '')
    {
        $url = add_query_arg([
            self::ACTION_ARG => $action,
            'order' => (int) $order_id,
            'key' => Orboni_LLMS_Orders::token($order_id),
        ], home_url('/'));

        // Added as it is: the placeholder's braces are what Orboni looks for.
        return $session !== '' ? $url.'&session='.$session : $url;
    }

    /**
     * The student back from the payment page. The page they come from (the
     * order's current one when the address does not name one of its own) is
     * read and applied first, so the order is right even before the webhook
     * comes, or without one; then: paid → LifterLMS's own page after a
     * purchase; on its way → the order, saying so; closed part paid → the
     * order, asking the student to contact the site; still open → that same
     * payment page, never another; ran out, or Orboni has no such page → the
     * course's checkout, which takes the order up again. By the page's back
     * link that page, and no other, is closed while it is open with nothing
     * paid on it, and an unpaid order goes back to that checkout, to pay again
     * or another way. Never a page money is on its way to (its "Cancel and go
     * back" shows while a payment confirms), nor one that ran out (its "Back
     * to the store", while a transfer sent at its last second may still
     * come): closed, that payment would be held for review. Nor one past its
     * time, another order's, or one with a coin chosen on it (an address was
     * shown, and the student may have sent from an exchange): that one is
     * left open with a note, once.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page; the order's own random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET['order'], $_GET['key'])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $order_id = absint(wp_unslash($_GET['order']));
        $key = sanitize_text_field(wp_unslash($_GET['key']));
        $from = isset($_GET['session']) ? sanitize_text_field(wp_unslash($_GET['session'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel'], true)) {
            return;
        }

        nocache_headers();
        $order = Orboni_LLMS_Orders::get($order_id);
        $token = $order ? (string) Orboni_LLMS_Orders::meta($order_id, Orboni_LLMS_Orders::META_TOKEN) : '';
        if (! $order || $token === '' || ! hash_equals($token, $key)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        // The page the student left, when it is one of the order's own; otherwise its current one.
        $id = in_array($from, Orboni_LLMS_Orders::sessions($order_id), true) ? $from : (string) Orboni_LLMS_Orders::meta($order_id, Orboni_LLMS_Orders::META_SESSION);
        $secret = Orboni_LLMS_Settings::secret_key();
        $session = null;
        $result = '';
        $spared = false;
        if ($id !== '' && $secret !== '' && ($order->get('status') === 'llms-pending' || Orboni_LLMS_Orders::unfinished($order_id))) {
            $api = new Orboni_LLMS_Api($secret);
            [$result, $session] = Orboni_LLMS_Orders::sync($order_id, $id);
            if ($action === 'cancel' && $result === 'applied' && Orboni_LLMS_Orders::picking($order, $session)) {
                // A coin chosen on it: an address was shown, and the student may have sent the payment from an exchange.
                $spared = true;
                if (Orboni_LLMS_Orders::spare($order_id, $id)) {
                    if (Orboni_LLMS_Orders::covers(Orboni_LLMS_Orders::get($order_id) ?: $order, $session)) {
                        /* translators: %s: Orboni checkout session id */
                        $line = __('The student went back from the Orboni payment page (session %s) after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. A payment that arrives on it still completes this order.', 'orboni-for-lifterlms');
                    } else {
                        /* translators: %s: Orboni checkout session id */
                        $line = __('The student went back from the Orboni payment page (session %s) after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. It no longer asks what this order costs now, so a payment that arrives on it does not complete the order by itself: a note here says so.', 'orboni-for-lifterlms');
                    }
                    Orboni_LLMS_Orders::note($order_id, sprintf($line, $id));
                }
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_LLMS_Orders::untouched($order, $session)) {
                // Nobody may be paying it (this order's, open, nothing paid, within its time, no coin chosen): closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_LLMS_Log::error(sprintf('Order %d: the student went back, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                } else {
                    // Paid in the meantime, it is answered as it is: the order follows that.
                    [$result, $read] = Orboni_LLMS_Orders::sync($order_id, $id);
                    $session = is_array($read) ? $read : $closed;
                    if (! empty($closed['closed_at'])) {
                        Orboni_LLMS_Orders::note($order_id, __('The student left the Orboni payment page by its back link; the page was closed.', 'orboni-for-lifterlms'));
                    }
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the student.
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_LLMS_Gateway::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
            }
            $order = Orboni_LLMS_Orders::get($order_id);
        }

        $status = (string) $order->get('status');
        if ($status === 'llms-completed') {
            $gateway = llms()->payment_gateways()->get_gateway_by_id(Orboni_LLMS_Settings::ID);
            if ($gateway) {
                $gateway->complete_transaction($order);
            }
        }

        if ($status !== 'llms-pending') {
            wp_safe_redirect($order->get_view_link(), 303);
            exit;
        }

        // Part paid on the page they came back from, still open and asking what the order costs: back to it, where the rest is asked for.
        if ($action === 'return' && self::open_page($order, $session, $id) && ($session['payment_status'] ?? '') === 'partially_paid') {
            Orboni_LLMS_Gateway::redirect_to($session['url']);
        }
        if (is_array($session) && self::waiting($session)) {
            llms_add_notice(self::told($session, $order_id), 'notice');
            wp_safe_redirect($order->get_view_link(), 303);
            exit;
        }
        if (is_array($session) && Orboni_LLMS_Gateway::part_paid_closed($session)) {
            llms_add_notice(Orboni_LLMS_Gateway::part_paid(), 'notice');
            wp_safe_redirect($order->get_view_link(), 303);
            exit;
        }

        // The page they came from, still open, asking less than the order costs now (re-priced since):
        // never sent back to it, nor told that a payment on it enrols them.
        $short = is_array($session) && ($session['id'] ?? '') === $id && ($session['status'] ?? '') === 'open'
            && ($action === 'return' || $spared) && ! Orboni_LLMS_Orders::covers($order, $session);

        // Still open: the page they came from, never another, whatever time it has left.
        if ($action === 'return' && self::open_page($order, $session, $id)) {
            Orboni_LLMS_Gateway::redirect_to($session['url']);
        }

        // Orboni could not be read: nothing is said to be paid or not. It has no such page
        // (`gone`): nothing can be paid on it, and the student is told as of a page that ran out.
        if (! is_array($session) && $result !== 'gone' && $id !== '' && $secret !== '') {
            llms_add_notice(__('Your payment could not be checked just now. If you paid, your order is completed by itself once the payment is confirmed; you can close this page.', 'orboni-for-lifterlms'), 'notice');
            wp_safe_redirect($order->get_view_link(), 303);
            exit;
        }

        if ($short) {
            $said = __('The payment page you left no longer matches what this order costs. If you already sent a payment to that page, please contact us: what you sent is not lost. Otherwise pay it here, with crypto or another way.', 'orboni-for-lifterlms');
        } elseif ($spared) {
            $said = __('Your order is kept: pay it here, with crypto or another way. If you already sent the payment to the page you left, you are enrolled once it is confirmed.', 'orboni-for-lifterlms');
        } elseif ($action === 'cancel') {
            $said = __('The crypto payment was cancelled. Your order is kept: pay it here, with crypto or another way.', 'orboni-for-lifterlms');
        } else {
            $said = __('The payment page closed before a payment arrived. Your order is kept: pay it again here.', 'orboni-for-lifterlms');
        }
        llms_add_notice($said, 'notice');
        wp_safe_redirect(self::checkout_url($order), 303);
        exit;
    }

    /**
     * Money arrived or on its way that does not complete the order by
     * itself yet: confirming, short of the amount on a page still open,
     * held, or paid against an order that now costs more.
     *
     * @param  array<string, mixed>  $session
     */
    private static function waiting(array $session)
    {
        return Orboni_LLMS_Gateway::money_moving($session);
    }

    private static function on_its_way()
    {
        return __('Your payment is on its way. You will be enrolled as soon as the network confirms the transfer; you can close this page.', 'orboni-for-lifterlms');
    }

    /**
     * What the student is told of a payment the order waits for, true for
     * its kind: on its way, arrived and being recorded, held for the site's
     * review, part of it on a page still open, money that left the chain, or
     * paid on a page that does not ask what the order costs now.
     *
     * @param  array<string, mixed>|null  $session  the page just read, or null for the order's pages as last read
     */
    public static function told($session, $order_id)
    {
        $order = Orboni_LLMS_Orders::get($order_id);
        $payment = is_array($session) ? (string) ($session['payment_status'] ?? '') : '';
        if (! is_array($session) || ! $order) {
            $kind = Orboni_LLMS_Orders::waits_for($order_id);
        } elseif ($payment === 'processing') {
            $kind = 'moving';
        } elseif ($payment !== 'paid' && ($session['review_reason'] ?? '') === 'reversed') {
            $kind = 'reversed';
        } elseif ($payment === 'held') {
            $kind = 'held';
        } elseif (in_array($payment, ['partially_paid', 'paid'], true) && ! Orboni_LLMS_Orders::covers($order, $session)) {
            $kind = 'short';
        } elseif ($payment === 'partially_paid') {
            $kind = 'part';
        } elseif ($payment === 'paid') {
            $kind = 'arrived';
        } else {
            $kind = Orboni_LLMS_Orders::waits_for($order_id);
        }

        switch ($kind) {
            case 'arrived':
                return __('Your payment has arrived, and your order is being completed. If it still shows Pending later, please contact us.', 'orboni-for-lifterlms');
            case 'held':
                return __('Your payment arrived and waits for a check by the site. You will be enrolled once it is accepted; you can close this page.', 'orboni-for-lifterlms');
            case 'part':
                return __('Part of your payment arrived. If the payment page is still open, send the rest there: you will be enrolled once all of it has arrived. Otherwise please contact us about this order: what you sent is not lost.', 'orboni-for-lifterlms');
            case 'short':
                return __('Your payment arrived, but it does not match what this order costs now. Please contact us about this order: what you sent is not lost.', 'orboni-for-lifterlms');
            case 'reversed':
                return __('Your payment is no longer confirmed on the network. Please contact us about this order.', 'orboni-for-lifterlms');
        }

        return self::on_its_way();
    }

    /**
     * The page the student came back from, still open (whatever time it has
     * left), with its address, and asking what the order costs now.
     *
     * @param  LLMS_Order  $order
     * @param  mixed  $session
     */
    private static function open_page($order, $session, $id)
    {
        return is_array($session) && ($session['id'] ?? '') === $id && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null) && Orboni_LLMS_Orders::covers($order, $session);
    }

    /**
     * The checkout for the order's plan: LifterLMS takes the student's
     * pending order up again there. The order's page if the plan is gone.
     *
     * @param  LLMS_Order  $order
     */
    public static function checkout_url($order)
    {
        $plan = llms_get_post((int) $order->get('plan_id'));
        $url = $plan instanceof LLMS_Access_Plan ? (string) $plan->get_checkout_url(false) : '';

        return $url !== '' && strpos($url, '#') !== 0 ? $url : $order->get_view_link();
    }

    /**
     * On the student's own order page, for a Pending crypto order: that the
     * payment is on its way, that part of it came on a page that closed, or
     * a link to pay it.
     */
    public static function order_page_line()
    {
        global $wp;
        $order_id = isset($wp->query_vars['orders']) ? absint($wp->query_vars['orders']) : 0;
        $order = $order_id ? Orboni_LLMS_Orders::get($order_id) : null;
        if (! $order || $order->get('payment_gateway') !== Orboni_LLMS_Settings::ID || $order->get('status') !== 'llms-pending' || get_current_user_id() !== (int) $order->get('user_id')) {
            return;
        }

        if (Orboni_LLMS_Orders::waiting($order_id)) {
            echo '<div class="llms-notice llms-info">'.esc_html(self::told(null, $order_id));
            // Part of it on a page still open: checking out again goes back to that page, where the rest is asked for.
            if (Orboni_LLMS_Orders::waits_for($order_id) === 'part' && Orboni_LLMS_Orders::rest_on_current($order_id)) {
                echo ' <a href="'.esc_url(self::checkout_url($order)).'">'.esc_html__('Pay the rest', 'orboni-for-lifterlms').'</a>';
            }
            echo '</div>';

            return;
        }
        if (Orboni_LLMS_Orders::part_paid_closed($order_id)) {
            // No link to pay: the student would pay all of it again.
            echo '<div class="llms-notice llms-info">'.esc_html(Orboni_LLMS_Gateway::part_paid()).'</div>';

            return;
        }

        echo '<div class="llms-notice llms-info">'.esc_html__('This order waits for its payment.', 'orboni-for-lifterlms')
            .' <a href="'.esc_url(self::checkout_url($order)).'">'.esc_html__('Pay with crypto', 'orboni-for-lifterlms').'</a></div>';
    }

    /** On the gateway's settings: what keeps crypto from the checkout, and test mode. */
    public static function settings_notices()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- which settings screen is open, read only.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($page !== 'llms-settings' || $tab !== 'checkout' || $section !== Orboni_LLMS_Settings::ID || ! current_user_can('manage_lifterlms')) {
            return;
        }

        $notices = [];
        $currency = Orboni_LLMS_Settings::currency();
        if (! Orboni_LLMS_Settings::supports_currency($currency)) {
            $notices[] = ['warning', sprintf(
                /* translators: 1: the site's currency code, e.g. ARS, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take prices in %1$s, this site\'s currency: crypto is not offered at checkout. It takes %2$s.', 'orboni-for-lifterlms'),
                $currency,
                implode(', ', array_keys(Orboni_LLMS_Settings::CURRENCIES))
            )];
        }

        $key = Orboni_LLMS_Settings::saved_secret_key();
        if ($key === '') {
            $notices[] = ['warning', __('Crypto is offered at checkout once its secret key is saved here.', 'orboni-for-lifterlms')];
        } elseif (Orboni_LLMS_Settings::secret_key() === '') {
            $notices[] = ['error', __('The secret key is not one: it starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work). Crypto is not offered at checkout until it is.', 'orboni-for-lifterlms')];
        }
        $webhook = Orboni_LLMS_Settings::saved_webhook_secret();
        if ($webhook !== '' && Orboni_LLMS_Settings::webhook_secret() === '') {
            $notices[] = ['error', __('The webhook signing secret starts with whsec_: until it does, webhooks are refused, and orders are completed only when the student comes back or at the next scheduled check, which can be hours later.', 'orboni-for-lifterlms')];
        }
        if (Orboni_LLMS_Settings::is_test_key()) {
            $notices[] = ['info', __('Crypto is in test mode: a test key makes test payments only. Open the payment page while signed in to your Orboni dashboard to simulate one.', 'orboni-for-lifterlms')];
        }

        foreach ($notices as [$type, $text]) {
            echo '<div class="notice notice-'.esc_attr($type).'"><p>'.esc_html($text).'</p></div>';
        }
    }
}
