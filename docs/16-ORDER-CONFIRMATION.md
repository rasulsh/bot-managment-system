# Order confirmation: telling Bot Guard about a verified payment

A bot can request any page of your shop, the order success page included. It cannot make your payment gateway confirm a payment. Since
2026.12.33 your shop's PHP can tell the guard when that confirmation happens. It is the one sign of a customer that no request can fake.

## The line

```php
if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }
```

* It takes nothing: no order number, name, phone or amount.
* It marks only the request that is running, in the guard's log.
* It changes no decision: no bypass, no lower score, no longer token, no cookie, no header. A confirmed customer can still be blocked;
  the panel then tells you about it.
* It never prints, never throws and does nothing when the guard is off (`function_exists` also covers a shop without Bot Guard).
* No request, header, cookie or URL can set the mark. Only PHP code of your shop can.

## Where it goes: OpenCart 2.0.3.1

In the controller of **your payment gateway**, `catalog/controller/payment/<gateway>.php`, in the method the gateway calls back (usually
`callback()`), **inside the branch where the server-side verification with the gateway has just succeeded**, next to the order update:

```php
public function callback() {
    // ... read what the gateway sent, then ask the gateway itself whether the payment is real ...
    if ($verified) {                       // your module's own test: the gateway answered "paid" to YOUR server
        $this->load->model('checkout/order');
        $this->model_checkout_order->addOrderHistory($order_id, $this->config->get('mygateway_order_status_id'));

        if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }

        $this->response->redirect($this->url->link('checkout/success'));
    }
    // failed, cancelled, pending: no call
}
```

The variable names differ from module to module; the place is the same. Rules:

* **Only after the verification.** Never on the fact that the callback was requested, and never on a `status=OK` parameter: anyone can
  send those.
* **Only the first time.** If the gateway answers "already verified" (a reload or a replayed callback), do not call it: whoever replays a
  callback address is not proven to be the buyer. (Zarinpal, for example: call it for code `100`, not for `101`.)
* **Not for methods that prove nothing:** cash on delivery, bank transfer, cheque, free checkout.
* **Not in the success page alone.** OpenCart 2.0.3.1 renders `checkout/success` without an order.
* Once per request is enough; more calls write nothing more.

**OCMOD / vQmod:** if a modification touches the file, the copy that runs is the one under `system/modification/` (or `vqmod/vqcache/`).
Edit the original file, then refresh: admin, Extensions, Modifications, Refresh. A module update can remove your line.

## Which visitor gets the mark

The guard marks the request that is running. Who that is depends on how your gateway comes back:

| How the gateway comes back | Who is marked |
|---|---|
| It redirects the customer's browser to your callback (a `GET`) | That browser: its device id (the guard's token cookie travels on this navigation), its address and User-Agent. This is the good case. |
| The customer's browser posts a form to your callback (a cross-site `POST`) | That browser, by address and User-Agent: browsers do not send the token cookie on a cross-site `POST`. The panel and the classifier also join the one device id that the same address and User-Agent used in the hour before, if there is exactly one. |
| The customer pays in one browser and returns in another (a bank app, an in-app browser) | Only the browser that returned. The one that filled the basket is not marked. |
| The gateway's **own server** calls your callback (IPN, for example PayPal Standard) | **Nobody.** The mark says "from a server" and holds no address, so the gateway's address does not count as a customer (see below). |
| An operator of yours, signed in to the shop's admin, makes a test order | Nobody: the mark says "staff". |

The guard decides "browser or server" from the request: a browser holds the token cookie, or asks for a page the way a browser does
(a `Mozilla/` User-Agent, `Accept: text/html`, a language list). Everything else is a server. A gateway server that sent all three of
those, as a browser does, could not be told apart and would be marked by its address. If your gateway does that, do not call the line in
its server callback; use the success-page check below.

**If your gateway only calls from its own server**, no visitor is marked, and the Health page says "Server calls only". To mark the
customer, call the line on a page the customer's browser loads, and only after your server has checked that this customer's order is
paid. In OpenCart 2.0.3.1 that is `catalog/controller/checkout/success.php`, at the top of `index()`, before the session is emptied:

```php
if (isset($this->session->data['order_id'])) {
    $this->load->model('checkout/order');
    $order = $this->model_checkout_order->getOrder($this->session->data['order_id']);
    // The status your gateway's verified server call sets, e.g. PayPal Standard's "completed" status.
    if ($order && (int)$order['order_status_id'] === (int)$this->config->get('pp_standard_completed_status_id')) {
        if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }
    }
}
```

The order id comes from the customer's own session and the status from your database, so a faked success page marks nothing. If the
server call arrives after the customer does, the status is not set yet and that order gets no mark.

## Check that it works

1. Make one real (or sandbox) payment **from an address that is not in `log_skip_ips`** and in a browser that is **not** signed in to
   the shop's admin. Otherwise there is no mark, or it says "staff".
2. In the panel, **Health and jobs → Order confirmation**: it shows the number of marks in the last 24 hours, where they came from and
   the time of the last one. "Connected" means a visitor was marked.

## What the panel and the classifier do with it

* **Cases:** a block that stops a confirmed customer raises a "Possible false positive" case marked **Confirmed customer**, ahead of
  the others, even for a single blocked request. "Keep the block" stays preselected: you decide. A solved CAPTCHA stays
  "Likely customer".
* **Visitor and request pages:** "Confirmed customer: your shop verified a payment".
* **Classifier labels:** once the training window holds at least one visitor mark, "completed a purchase" comes **only** from the marks;
  requests for the checkout and success pages label nobody. A confirmed customer who matches one of your block rules is left out of
  training instead of being labelled a bot. Without visitor marks the old page rule applies, and the Models page says order
  confirmation is not connected.
* A visitor is recognised by the device id, or by the same address and User-Agent on requests without one for 24 hours around the mark.
  Behind a shared address (carrier NAT) another person with the exact same browser, and no device id, can be taken for the customer.
  This only protects them from a bot label and raises their blocked requests in the panel; it opens no door.

## Removing it

Delete the line from the gateway controller. Nothing else is needed. An older Bot Guard ignores the lines already in the log.
