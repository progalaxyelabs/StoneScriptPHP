#!/usr/bin/env bash
# Real-Postgres check of the Subscriptions SQL (no mocks). Needs docker + postgres:16-alpine.
# Run: bash tests/Integration/sql/subscription-sql.test.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
S="$ROOT/src/Subscriptions/Schema"
MT="$ROOT/src/Templates/Tenancy/main"
C="ssp-subsql-$$"
docker run -d --rm --network none --name "$C" -e POSTGRES_PASSWORD=x postgres:16-alpine >/dev/null
trap 'docker stop "$C" >/dev/null 2>&1 || true' EXIT
for i in $(seq 1 40); do docker exec "$C" pg_isready -U postgres >/dev/null 2>&1 && break; sleep 1; done
sleep 2
# tenant_id columns are uuid (17.7.0): the test names (t_new, t_w1, ...) are mapped to a fixed uuid per name (md5), whole words only.
U() { printf '%s' "$1" | perl -MDigest::MD5=md5_hex -ne 'my $h=md5_hex($_); print join("-", substr($h,0,8), substr($h,8,4), substr($h,12,4), substr($h,16,4), substr($h,20,12))'; }
q() {
  if [ "${1:-}" = -c ]; then
    local sql; sql=$(printf '%s' "$2" | perl -MDigest::MD5=md5_hex -pe 's/\bt_\w+/my $h=md5_hex($&); join("-", substr($h,0,8), substr($h,8,4), substr($h,12,4), substr($h,16,4), substr($h,20,12))/ge')
    shift 2
    docker exec -i "$C" psql -U postgres -v ON_ERROR_STOP=1 -tA -c "$sql" "$@"
  else
    docker exec -i "$C" psql -U postgres -v ON_ERROR_STOP=1 -tA "$@"
  fi
}
# Main-database actor contract: every subscription function calls framework_assert_actor FIRST, with the
# (actor id, actor role) the framework sends. Loaded into each database the functions go into, before them.
# AP = platform service account (kind platform: the 'system' and 'public' scopes); AV = public reader (the 'public' scope only);
# PERSON = a person's identity, which is not a service account at all (refused by both scopes).
AP=aaaaaaaa-0000-4000-8000-00000000a001
AV=aaaaaaaa-0000-4000-8000-00000000a002
PERSON=eeeeeeee-0000-4000-8000-00000000e001
actors() {
  q -d "$1" < "$MT/tables/framework_service_actors.pgsql.template" >/dev/null
  q -d "$1" < "$MT/functions/framework_assert_actor.pgsql.template" >/dev/null
  q -d "$1" -c "INSERT INTO framework_service_actors (id, name, kind) VALUES ('$AP','platform','platform'),('$AV','visitor','public_reader')" >/dev/null
}
actors postgres
# Upgrade order of an existing install, as the gateway deploys it: the OLD tables exist, then
# functions are deployed BEFORE the new table, then the new table (sub_013) is created.
for f in tables/sub_010_subscription_plans.pgsql tables/sub_011_subscriptions.pgsql tables/sub_012_subscription_payments.pgsql \
         functions/_sub_tenant_uuid.pgsql functions/sub_get_status.pgsql functions/sub_activate.pgsql functions/sub_get_plan.pgsql \
         functions/sub_record_order.pgsql functions/sub_apply_order_payment.pgsql functions/sub_reverse_order_payment.pgsql \
         tables/sub_013_subscription_orders.pgsql; do
  q < "$S/$f" >/dev/null
done
# Schema files are re-runnable (existing installs re-apply them).
q < "$S/tables/sub_013_subscription_orders.pgsql" >/dev/null 2>&1
fail=0
check() { if [ "$2" != "$3" ]; then echo "FAIL: $1 (got '$2', want '$3')"; fail=1; else echo "ok - $1"; fi; }
raises() { local out; out=$(q -c "$2" 2>&1 || true); case "$out" in *"$3"*) echo "ok - $1";; *) echo "FAIL: $1 ($out)"; fail=1;; esac; }
ins() { q -c "INSERT INTO subscriptions(platform_code,tenant_id,plan_code,status,expires_at) VALUES ('p','$1','pro','$2', NOW() + interval '$3');" >/dev/null; }
active() { q -c "SELECT (sub_get_status('$AP', NULL, '$1')->>'is_active')"; }
left() { q -c "SELECT ROUND(EXTRACT(EPOCH FROM (expires_at - NOW()))/86400) FROM subscriptions WHERE platform_code='p' AND tenant_id='$1'"; }
status() { q -c "SELECT status FROM subscriptions WHERE platform_code='p' AND tenant_id='$1'"; }

q -c "INSERT INTO subscription_plans(platform_code,plan_code,display_name,amount_cents,currency,duration_days) VALUES
  ('p','pro','Pro',499900,'INR',365), ('p','month','Month',49900,'INR',30), ('p','usd','USD',9900,'USD',30),
  ('p','free','Free',0,'INR',30);
  INSERT INTO subscription_plans(platform_code,plan_code,display_name,amount_cents,currency,duration_days,is_active) VALUES ('p','old','Old',100,'INR',30,false);" >/dev/null

# --- actor contract: a NULL actor and an actor of the wrong kind are refused, one pair per scope
raises "system scope: NULL actor is refused"            "SELECT sub_get_status(NULL, NULL, 'x')" "actor_required"
raises "system scope: public reader is not a system actor" "SELECT sub_get_status('$AV', NULL, 'x')" "actor_not_allowed"
raises "system scope: a person is not a service account"  "SELECT sub_get_status('$PERSON', NULL, 'x')" "actor_not_allowed"
raises "public scope: NULL actor is refused"            "SELECT sub_get_plan(NULL, NULL, 'p', 'pro')" "actor_required"
raises "public scope: a person is not the public reader" "SELECT sub_get_plan('$PERSON', NULL, 'p', 'pro')" "actor_not_allowed"

# --- is_active rule
ins t_trial   trial      '10 days';  check "trial future is active"        "$(active t_trial)" true
ins t_active  active     '10 days';  check "active future is active"       "$(active t_active)" true
ins t_cancel  cancelled  '10 days';  check "cancelled future stays active" "$(active t_cancel)" true
ins t_susp    suspended  '10 days';  check "suspended never active"        "$(active t_susp)" false
ins t_ref     refunded   '10 days';  check "refunded never active"         "$(active t_ref)" false
ins t_cb      chargeback '10 days';  check "chargeback never active"       "$(active t_cb)" false
ins t_past    active     '-1 day';   check "active past is inactive"       "$(active t_past)" false
ins t_cpast   cancelled  '-1 day';   check "cancelled past is inactive"    "$(active t_cpast)" false

# --- sub_activate (admin path) renewal stacking
days() { q -c "SELECT ROUND(EXTRACT(EPOCH FROM ((sub_activate('$AP', NULL, 'p','$1','pro',30)->>'expires_at')::timestamptz - NOW()))/86400)"; }
check "active renewal stacks (10+30)"                 "$(days t_active)" 40
check "cancelled-at-period-end renewal stacks (10+30)" "$(days t_cancel)" 40
check "trial renewal restarts from now (30)"          "$(days t_trial)" 30
check "expired renewal restarts from now (30)"        "$(days t_past)" 30
check "suspended renewal restarts from now (30)"      "$(days t_susp)" 30
check "after renewal cancelled row is active status"  "$(status t_cancel)" active
check "a payment renewal reactivates a suspended row" "$(status t_susp)" active

# --- sub_activate: owner_email is not replaced by a payer e-mail; currency is the plan's
q -c "UPDATE subscriptions SET owner_email='owner@example.com' WHERE tenant_id='t_active'" >/dev/null
q -c "SELECT sub_activate('$AP', NULL, 'p','t_active','usd',30,'pay_adm_usd','attacker@example.com',NULL,9900,'card',NULL)" >/dev/null
check "sub_activate keeps the existing owner_email"   "$(q -c "SELECT owner_email FROM subscriptions WHERE tenant_id='t_active'")" owner@example.com
check "sub_activate records the plan currency"        "$(q -c "SELECT currency FROM subscription_payments WHERE gateway_payment_id='pay_adm_usd'")" USD

# --- sub_record_order
check "record order for a priced plan"                "$(q -c "SELECT sub_record_order('$AP', NULL, 'p','t_new','pro','order_1',499900,'inr')->>'currency'")" INR
check "re-recording the same order is idempotent"     "$(q -c "SELECT sub_record_order('$AP', NULL, 'p','t_new','pro','order_1',499900,'INR')->>'tenant_id'")" "$(U t_new)"
raises "re-recording an order id for another tenant raises" "SELECT sub_record_order('$AP', NULL, 'p','t_other','pro','order_1',499900,'INR')" "already recorded"
raises "order amount must equal the plan price"       "SELECT sub_record_order('$AP', NULL, 'p','t_new','pro','order_x',100,'INR')" "costs"
raises "order currency must equal the plan currency"  "SELECT sub_record_order('$AP', NULL, 'p','t_new','pro','order_x',499900,'USD')" "costs"
raises "inactive plan cannot be ordered"              "SELECT sub_record_order('$AP', NULL, 'p','t_new','old','order_x',100,'INR')" "not an active plan"
raises "unpriced plan cannot be ordered"              "SELECT sub_record_order('$AP', NULL, 'p','t_new','free','order_x',0,'INR')" "no price"
raises "unknown platform plan cannot be ordered"      "SELECT sub_record_order('$AP', NULL, 'other','t_new','pro','order_x',499900,'INR')" "not an active plan"

# --- sub_apply_order_payment
apply() { q -c "SELECT sub_apply_order_payment('$AP', NULL, 'p','$1','$2','captured',$3,'$4','upi',NULL)->>'result'"; }
check "payment of an unknown order is not ours"       "$(apply order_nope pay_x 499900 INR)" not_our_order
check "...and creates no subscription row"            "$(q -c "SELECT COUNT(*) FROM subscriptions WHERE tenant_id='t_new'")" 0
check "other platform's order is not ours"            "$(q -c "SELECT sub_apply_order_payment('$AP', NULL, 'other','order_1','pay_x','captured',499900,'INR','upi',NULL)->>'result'")" not_our_order
check "underpaid payment is refused"                  "$(apply order_1 pay_under 100 INR)" amount_mismatch
check "overpaid payment is refused"                   "$(apply order_1 pay_over 999999 INR)" amount_mismatch
check "wrong currency is refused"                     "$(apply order_1 pay_usd 499900 USD)" currency_mismatch
check "non-captured payment is refused"               "$(q -c "SELECT sub_apply_order_payment('$AP', NULL, 'p','order_1','pay_auth','authorized',499900,'INR','upi',NULL)->>'result'")" not_captured
check "missing payment status fails closed"           "$(q -c "SELECT sub_apply_order_payment('$AP', NULL, 'p','order_1','pay_nostatus',NULL,499900,'INR','upi',NULL)->>'result'")" not_captured
check "refused payments wrote nothing"                "$(q -c "SELECT (SELECT COUNT(*) FROM subscriptions WHERE tenant_id='t_new') + (SELECT COUNT(*) FROM subscription_payments WHERE tenant_id='t_new')")" 0
check "first payment with no subscription row applies" "$(apply order_1 pay_1 499900 INR)" applied
check "...creates the subscription, active"            "$(active t_new)" true
check "...for the order's plan duration"               "$(left t_new)" 365
check "...on the order's plan"                         "$(q -c "SELECT plan_code FROM subscriptions WHERE tenant_id='t_new'")" pro
check "...owner_email untouched (no payer e-mail)"     "$(q -c "SELECT COALESCE(owner_email,'<null>') FROM subscriptions WHERE tenant_id='t_new'")" '<null>'
check "replay of the same payment is a no-op"          "$(apply order_1 pay_1 499900 INR)" already_applied
check "...expiry unchanged"                            "$(left t_new)" 365
check "a second payment on a paid order grants nothing" "$(apply order_1 pay_dup 499900 INR)" order_already_paid
check "...expiry still unchanged"                      "$(left t_new)" 365
check "one payment row recorded"                       "$(q -c "SELECT COUNT(*) FROM subscription_payments WHERE tenant_id='t_new'")" 1
q -c "SELECT sub_record_order('$AP', NULL, 'p','t_usd','usd','order_usd',9900,'USD')" >/dev/null
apply order_usd pay_usd_ok 9900 USD >/dev/null
check "payment row carries the order currency"         "$(q -c "SELECT currency FROM subscription_payments WHERE gateway_payment_id='pay_usd_ok'")" USD
# payment recorded by hand first (operator), then the webhook arrives
q -c "SELECT sub_record_order('$AP', NULL, 'p','t_man','month','order_man',49900,'INR')" >/dev/null
q -c "SELECT sub_activate('$AP', NULL, 'p','t_man','month',30,'pay_man',NULL,NULL,49900,'upi',NULL)" >/dev/null
check "payment activated by hand first: no second period" "$(apply order_man pay_man 49900 INR)" payment_already_recorded
check "...expiry is the one manual period"             "$(left t_man)" 30

# --- sub_reverse_order_payment
rev() { q -c "SELECT sub_reverse_order_payment('$AP', NULL, 'p','$1','$2',$3,${4:-NULL})"; }
res() { rev "$@" | sed -E 's/.*"result" : "([a-z_]+)".*/\1/'; }
order() { q -c "SELECT sub_record_order('$AP', NULL, 'p','$1','pro','$2',499900,'INR')" >/dev/null; apply "$2" "$3" 499900 INR >/dev/null; }
shift_days() { q -c "UPDATE subscription_orders SET period_start=period_start - interval '$2 days', period_end=period_end - interval '$2 days' WHERE tenant_id='$1';
                     UPDATE subscriptions SET expires_at=expires_at - interval '$2 days' WHERE tenant_id='$1'" >/dev/null; }

# duplicate payment (two orders) refunded: only that period goes
order t_dup o_dup1 p_dup1; order t_dup o_dup2 p_dup2
check "two paid orders stack (730)"                    "$(left t_dup)" 730
check "full refund of the duplicate"                   "$(res p_dup2 refunded 499900)" reversed
check "...removes only its 365 days"                   "$(left t_dup)" 365
check "...subscription stays active"                   "$(active t_dup)" true
check "...the other payment's row is untouched"        "$(q -c "SELECT status FROM subscription_orders WHERE gateway_order_id='o_dup1'")" paid

# old payment charged back after its period was used up: renewal untouched
order t_old o_old1 p_old1; order t_old o_old2 p_old2
shift_days t_old 400
check "renewal period remains (330)"                   "$(left t_old)" 330
check "chargeback of the used-up old payment"          "$(res p_old1 chargeback 499900)" reversed
check "...removes nothing from the renewal"            "$(left t_old)" 330
check "...subscription stays active"                   "$(active t_old)" true

# chargeback mid-period with a stacked renewal: only the unused part goes
order t_mid o_mid1 p_mid1; order t_mid o_mid2 p_mid2
shift_days t_mid 100
check "mid: 630 days left before"                      "$(left t_mid)" 630
check "chargeback of the current period"               "$(res p_mid1 chargeback 499900)" reversed
check "...removes its unused 265 days"                 "$(left t_mid)" 365
check "...the renewal now starts now"                  "$(q -c "SELECT ROUND(EXTRACT(EPOCH FROM (period_start - NOW()))/86400) FROM subscription_orders WHERE gateway_order_id='o_mid2'")" 0
check "...subscription stays active"                   "$(active t_mid)" true
check "refund of the renewal after that"               "$(res p_mid2 refunded 499900)" reversed
check "...nothing left: inactive"                      "$(active t_mid)" false
check "...status refunded"                             "$(status t_mid)" refunded

# single payment: full refund revokes; replay no-op; lost dispute relabels
order t_one o_one p_one
check "single payment full refund"                     "$(res p_one refunded 499900)" reversed
check "...not active"                                  "$(active t_one)" false
check "...status refunded"                             "$(status t_one)" refunded
check "...payment row refunded"                        "$(q -c "SELECT status FROM subscription_payments WHERE gateway_payment_id='p_one'")" refunded
check "replayed refund is a no-op"                     "$(res p_one refunded 499900)" already_applied
check "lost dispute after refund relabels"             "$(rev p_one chargeback 499900 | grep -o '"status" : "[a-z]*"')" '"status" : "chargeback"'
check "a new paid order after a refund reactivates"    "$(q -c "SELECT sub_record_order('$AP', NULL, 'p','t_one','pro','o_one_b',499900,'INR')" >/dev/null; apply o_one_b p_one_b 499900 INR)" applied
check "...active again"                                "$(active t_one)" true

# partial refunds: access unchanged until the total reaches the full amount
order t_part o_part p_part
check "partial refund"                                 "$(res p_part refunded 1000)" partial
check "...access unchanged"                            "$(left t_part)" 365
check "replayed partial refund"                        "$(res p_part refunded 1000)" partial
check "...stored total does not double count"          "$(q -c "SELECT amount_reversed_cents FROM subscription_orders WHERE gateway_order_id='o_part'")" 1000
check "refunds adding up to the full amount"           "$(res p_part refunded 499900)" reversed
check "...then the period goes"                        "$(active t_part)" false

# not ours / no ledger / unknown amount / bad kind
check "reversal of an unknown payment is not ours"     "$(res pay_nope refunded 500)" not_ours
check "reversal is platform-scoped"                    "$(q -c "SELECT sub_reverse_order_payment('$AP', NULL, 'other','p_dup1','refunded',499900,'o_dup1')->>'result'")" not_ours
check "payment recorded without an order: no ledger"   "$(res pay_adm_usd refunded 9900)" no_ledger
check "...its subscription time is left alone"         "$(active t_active)" true
check "unknown reversed amount"                        "$(q -c "SELECT sub_reverse_order_payment('$AP', NULL, 'p','p_dup1','refunded',NULL,NULL)->>'result'")" unknown_amount
raises "reverse rejects a non-reversal kind"           "SELECT sub_reverse_order_payment('$AP', NULL, 'p','p_dup1','active',1,NULL)" "must be refunded or chargeback"

# W1: a suspended tenant pays again; a later refund of the EARLIER payment must not eat the new period.
# Timeline: A paid (365 d) -> 60 days used -> suspended -> B paid (restarts from now) -> A refunded.
order t_w1 o_w1a p_w1a
shift_days t_w1 60
q -c "UPDATE subscriptions SET status='suspended' WHERE tenant_id='t_w1'" >/dev/null
check "W1: suspended with paid time left is inactive"  "$(active t_w1)" false
q -c "SELECT sub_record_order('$AP', NULL, 'p','t_w1','pro','o_w1b',499900,'INR')" >/dev/null
check "W1: payment B while suspended applies"          "$(apply o_w1b p_w1b 499900 INR)" applied
check "W1: ...restarts from now (365)"                 "$(left t_w1)" 365
check "W1: ...A's period is clamped to end now"        "$(q -c "SELECT ROUND(EXTRACT(EPOCH FROM (period_end - NOW()))/86400) FROM subscription_orders WHERE gateway_order_id='o_w1a'")" 0
check "W1: ...periods no longer overlap"               "$(q -c "SELECT (a.period_end <= b.period_start) FROM subscription_orders a, subscription_orders b WHERE a.gateway_order_id='o_w1a' AND b.gateway_order_id='o_w1b'")" t
check "W1: full refund of the earlier payment A"       "$(res p_w1a refunded 499900)" reversed
check "W1: ...removes nothing from B (365 left)"       "$(left t_w1)" 365
check "W1: ...B's period is untouched"                 "$(q -c "SELECT ROUND(EXTRACT(EPOCH FROM (period_end - NOW()))/86400) FROM subscription_orders WHERE gateway_order_id='o_w1b'")" 365
check "W1: ...still active"                            "$(active t_w1)" true
check "W1: refund of B then removes B's time"          "$(res p_w1b refunded 499900)" reversed
check "W1: ...nothing left"                            "$(active t_w1)" false
# W1 via admin activation: same timeline, but an operator activates the suspended tenant instead of a payment.
order t_w1adm o_w1adm p_w1adm
shift_days t_w1adm 60
q -c "UPDATE subscriptions SET status='suspended' WHERE tenant_id='t_w1adm'" >/dev/null
q -c "SELECT sub_activate('$AP', NULL, 'p','t_w1adm','pro',365)" >/dev/null
check "W1 admin: activation restarts from now (365)"   "$(left t_w1adm)" 365
check "W1 admin: ...A's period is clamped to end now"  "$(q -c "SELECT ROUND(EXTRACT(EPOCH FROM (period_end - NOW()))/86400) FROM subscription_orders WHERE gateway_order_id='o_w1adm'")" 0
check "W1 admin: refund of the earlier payment A"      "$(res p_w1adm refunded 499900)" reversed
check "W1 admin: ...removes nothing from the grant"    "$(left t_w1adm)" 365
# an active renewal still stacks and is NOT clamped
order t_w1s o_w1s1 p_w1s1; order t_w1s o_w1s2 p_w1s2
check "W1: active renewal still stacks (730)"          "$(left t_w1s)" 730
check "W1: ...first period not clamped"                "$(q -c "SELECT ROUND(EXTRACT(EPOCH FROM (period_end - NOW()))/86400) FROM subscription_orders WHERE gateway_order_id='o_w1s1'")" 365

# W2: refund arrives BEFORE the capture is applied (capture delivered late / retried).
q -c "SELECT sub_record_order('$AP', NULL, 'p','t_w2','pro','o_w2',499900,'INR')" >/dev/null
check "W2: refund before capture marks the order"      "$(res p_w2 refunded 499900 "'o_w2'")" reversed_before_capture
check "W2: ...order status refunded"                   "$(q -c "SELECT status||'/'||reversed_payment_id FROM subscription_orders WHERE gateway_order_id='o_w2'")" refunded/p_w2
check "W2: the late capture is refused"                "$(apply o_w2 p_w2 499900 INR)" order_reversed
check "W2: ...no subscription row, no payment row"     "$(q -c "SELECT (SELECT COUNT(*) FROM subscriptions WHERE tenant_id='t_w2') + (SELECT COUNT(*) FROM subscription_payments WHERE tenant_id='t_w2')")" 0
check "W2: ...late order.paid refused too"             "$(apply o_w2 p_w2 499900 INR)" order_reversed
check "W2: ...another payment on the order refused"    "$(apply o_w2 p_w2_other 499900 INR)" order_reversed
check "W2: replayed refund is a no-op"                 "$(res p_w2 refunded 499900 "'o_w2'")" already_applied
check "W2: lost dispute after relabels the order"      "$(res p_w2 chargeback 499900 "'o_w2'"; q -c "SELECT status FROM subscription_orders WHERE gateway_order_id='o_w2'")" "already_applied
chargeback"
# a lost dispute (not a refund) before capture, and a PARTIAL refund before capture, block the order too
q -c "SELECT sub_record_order('$AP', NULL, 'p','t_w2d','pro','o_w2d',499900,'INR'); SELECT sub_record_order('$AP', NULL, 'p','t_w2p','pro','o_w2p',499900,'INR')" >/dev/null
check "W2: lost dispute before capture"                "$(res p_w2d chargeback NULL "'o_w2d'")" reversed_before_capture
check "W2: ...capture refused"                         "$(apply o_w2d p_w2d 499900 INR)" order_reversed
check "W2: partial refund before capture"              "$(res p_w2p refunded 1000 "'o_w2p'")" reversed_before_capture
check "W2: ...capture refused (human decides)"         "$(apply o_w2p p_w2p 499900 INR)" order_reversed
check "W2: reversal with an unknown order id"          "$(res p_w2x refunded 499900 "'o_nope'")" not_ours
check "W2: reversal is platform-scoped by order too"   "$(q -c "SELECT sub_reverse_order_payment('$AP', NULL, 'other','p_w2y','refunded',499900,'o_dup1')->>'result'")" not_ours
check "W2: reversal of a non-applied 2nd payment on a paid order" "$(res p_dup_other refunded 499900 "'o_dup1'")" other_payment
check "W2: ...the paid order is untouched"             "$(q -c "SELECT status||'/'||COALESCE(reversed_payment_id,'-') FROM subscription_orders WHERE gateway_order_id='o_dup1'")" paid/-
check "W2: normal order (refund AFTER capture) still applies then reverses" "$(order t_w2n o_w2n p_w2n; res p_w2n refunded 499900 "'o_w2n'")" reversed

# O2: a lost dispute is a FULL reversal, also after a partial refund
order t_o2 o_o2 p_o2
check "O2: partial refund first"                       "$(res p_o2 refunded 1000)" partial
check "O2: ...still active"                            "$(active t_o2)" true
check "O2: lost dispute on the rest is a full reversal" "$(res p_o2 chargeback 498900)" reversed
check "O2: ...access gone"                             "$(active t_o2)" false
check "O2: ...status chargeback"                       "$(status t_o2)" chargeback
check "O2: ...order amount fully reversed"             "$(q -c "SELECT amount_reversed_cents||'/'||status FROM subscription_orders WHERE gateway_order_id='o_o2'")" 499900/chargeback
order t_o2n o_o2n p_o2n
check "O2: lost dispute with no amount is still full"  "$(res p_o2n chargeback NULL)" reversed
check "O2: ...access gone"                             "$(active t_o2n)" false

# 17.7.0: tenant_id is uuid. A malformed id finds nothing on a read and is refused on a write (never stored as a guess).
check "tenant_id columns are uuid"                     "$(q -c "SELECT string_agg(data_type, ',') FROM information_schema.columns WHERE column_name='tenant_id' AND table_name IN ('subscriptions','subscription_payments','subscription_orders')")" uuid,uuid,uuid
check "sub_get_status of a non-uuid id finds nothing"  "$(q -c "SELECT COALESCE(sub_get_status('$AP', NULL, 'not-a-uuid')::text,'<null>')")" '<null>'
raises "sub_activate with a non-uuid tenant id is refused" "SELECT sub_activate('$AP', NULL, 'p','not-a-uuid','pro',30)" "tenant_id not-a-uuid is not a uuid"
raises "sub_record_order with a non-uuid tenant id is refused" "SELECT sub_record_order('$AP', NULL, 'p','not-a-uuid','pro','order_bad',499900,'INR')" "tenant_id not-a-uuid is not a uuid"
check "_sub_tenant_uuid folds upper case"               "$(q -c "SELECT _sub_tenant_uuid('$AP', NULL, 'AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA')")" aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa
# --- Real upgrade from 17.6.x: OLD TEXT tables with rows -> new functions (must work on TEXT) -> migration -> types, FKs, orphan,
# non-uuid refusal, re-run. Each scenario has its own database. The gateway's change-column-type wrapper is reproduced verbatim.
GWFN="CREATE OR REPLACE FUNCTION _stonescriptdb_gateway_change_column_type(p_table_name TEXT, p_column_name TEXT, p_new_type TEXT, p_migration_function TEXT) RETURNS void AS \$\$ BEGIN EXECUTE format('SELECT %I(%L, %L, %L)', p_migration_function, p_table_name, p_column_name, p_new_type); END; \$\$ LANGUAGE plpgsql;"
MIG="$S/migrations/20261226_090000_sub_tenant_id_uuid.pgsql"
FUNCS="functions/_sub_tenant_uuid.pgsql functions/sub_get_status.pgsql functions/sub_activate.pgsql functions/sub_get_plan.pgsql functions/sub_record_order.pgsql functions/sub_apply_order_payment.pgsql functions/sub_reverse_order_payment.pgsql"
old_db() {  # $1 = database: old (17.6.x) TEXT tables + gateway wrapper + the actor contract
  q -c "CREATE DATABASE $1" >/dev/null
  q -d "$1" -c "$GWFN" >/dev/null
  actors "$1"
  for f in tables/sub_010_subscription_plans.pgsql tables/sub_011_subscriptions.pgsql tables/sub_012_subscription_payments.pgsql tables/sub_013_subscription_orders.pgsql; do
    perl -pe 's/tenant_id UUID/tenant_id TEXT/' "$S/$f" | q -d "$1" >/dev/null
  done
}
types() { q -d "$1" -c "SELECT string_agg(table_name||':'||data_type, ',' ORDER BY table_name) FROM information_schema.columns WHERE column_name='tenant_id' AND table_name IN ('subscriptions','subscription_payments','subscription_orders')"; }
A=aaaaaaaa-0000-0000-0000-000000000001; B=bbbbbbbb-0000-0000-0000-000000000002

old_db upg
check "upgrade: the old tables are TEXT"               "$(types upg)" "subscription_orders:text,subscription_payments:text,subscriptions:text"
q -d upg -c "INSERT INTO subscriptions(platform_code,tenant_id,plan_code,status,expires_at) VALUES ('p','$A','pro','active',NOW()+interval '10 days'),('p','$B','pro','active',NOW()+interval '10 days');
  INSERT INTO subscription_payments(subscription_id,platform_code,tenant_id,amount_cents,gateway_payment_id) SELECT id,'p',tenant_id,100,'pay_a' FROM subscriptions WHERE tenant_id='$A';
  INSERT INTO subscription_plans(platform_code,plan_code,display_name,amount_cents,currency,duration_days) VALUES ('p','pro','Pro',499900,'INR',365);
  INSERT INTO subscription_orders(platform_code,tenant_id,plan_code,gateway_order_id,amount_cents,currency,duration_days) VALUES ('p','$A','pro','o_up',499900,'INR',365);" >/dev/null
for f in $FUNCS; do q -d upg < "$S/$f" >/dev/null; done
check "upgrade: new functions read a TEXT column"      "$(q -d upg -c "SELECT sub_get_status('$AP', NULL, '$A')->>'is_active'")" true
check "upgrade: ...sub_activate extends on TEXT"       "$(q -d upg -c "SELECT (sub_activate('$AP', NULL, 'p','$A','pro',30)->>'plan_code')")" pro
check "upgrade: ...sub_activate creates on TEXT"       "$(q -d upg -c "SELECT (sub_activate('$AP', NULL, 'p','cccccccc-0000-0000-0000-000000000003','pro',30)->>'plan_code')")" pro
check "upgrade: ...sub_record_order is idempotent on TEXT" "$(q -d upg -c "SELECT sub_record_order('$AP', NULL, 'p','$A','pro','o_up',499900,'INR')->>'order_id'")" o_up
check "upgrade: ...a non-uuid id still reads nothing"  "$(q -d upg -c "SELECT COALESCE(sub_get_status('$AP', NULL, 'nope')::text,'<null>')")" '<null>'
q -d upg -c "CREATE TABLE tenants (uuid UUID PRIMARY KEY); INSERT INTO tenants VALUES ('$A'),('cccccccc-0000-0000-0000-000000000003');" >/dev/null
out=$(q -d upg < "$MIG" 2>&1)
check "upgrade: all three columns are uuid"            "$(types upg)" "subscription_orders:uuid,subscription_payments:uuid,subscriptions:uuid"
check "upgrade: tenant_id values kept"                 "$(q -d upg -c "SELECT count(*) FROM subscriptions WHERE tenant_id IN ('$A','$B')")" 2
check "upgrade: three foreign keys to tenants(uuid)"   "$(q -d upg -c "SELECT count(*) FROM pg_constraint WHERE contype='f' AND confrelid='tenants'::regclass AND conrelid IN ('subscriptions'::regclass,'subscription_payments'::regclass,'subscription_orders'::regclass)")" 3
check "upgrade: ON DELETE NO ACTION (never cascade)"   "$(q -d upg -c "SELECT string_agg(DISTINCT confdeltype::text, ',') FROM pg_constraint WHERE confrelid='tenants'::regclass")" a
check "upgrade: subscriptions key stays NOT VALID (orphan)" "$(q -d upg -c "SELECT convalidated FROM pg_constraint WHERE conname='subscriptions_tenant_fk'")" f
check "upgrade: ...payments and orders keys validated" "$(q -d upg -c "SELECT string_agg(convalidated::text, ',' ORDER BY conname) FROM pg_constraint WHERE conname IN ('subscription_payments_tenant_fk','subscription_orders_tenant_fk')")" true,true
case "$out" in *"subscriptions has 1 row(s) whose tenant no longer exists"*) echo "ok - upgrade: the orphan is reported";; *) echo "FAIL: upgrade: orphan not reported ($out)"; fail=1;; esac
check "upgrade: the orphan row is untouched"           "$(q -d upg -c "SELECT count(*) FROM subscriptions WHERE tenant_id='$B'")" 1
check "upgrade: tenant_id indexes exist"               "$(q -d upg -c "SELECT count(*) FROM pg_indexes WHERE indexname IN ('idx_subscriptions_tenant','idx_subscription_payments_tenant','idx_subscription_orders_tenant_id')")" 3
check "upgrade: functions work on the UUID column"     "$(q -d upg -c "SELECT sub_get_status('$AP', NULL, '$A')->>'is_active'")" true
check "upgrade: re-run is a no-op"                     "$(q -d upg < "$MIG" >/dev/null 2>&1; echo $?; types upg)" "0
subscription_orders:uuid,subscription_payments:uuid,subscriptions:uuid"
check "upgrade: a new row of a missing tenant is refused (key checks new rows)" "$(q -d upg -c "INSERT INTO subscriptions(platform_code,tenant_id,expires_at) VALUES ('p','dddddddd-0000-0000-0000-000000000004',NOW())" 2>&1 | grep -c 'violates foreign key')" 1
q -d upg -c "DELETE FROM subscriptions WHERE tenant_id='$B'" >/dev/null
q -d upg < "$MIG" >/dev/null 2>&1
check "upgrade: once the orphan is gone the key validates" "$(q -d upg -c "SELECT convalidated FROM pg_constraint WHERE conname='subscriptions_tenant_fk'")" t

old_db bad
q -d bad -c "INSERT INTO subscriptions(platform_code,tenant_id,expires_at) VALUES ('p','not-a-uuid',NOW()),('p','$A',NOW())" >/dev/null
out=$(q -d bad < "$MIG" 2>&1 || true)
case "$out" in *"subscriptions.tenant_id has 1 value(s) that are not a uuid"*"SELECT id, tenant_id FROM subscriptions WHERE tenant_id !~*"*) echo "ok - non-uuid: refused with the count and the finding query";; *) echo "FAIL: non-uuid not refused clearly ($out)"; fail=1;; esac
check "non-uuid: nothing changed"                      "$(types bad | tr ',' '\n' | grep -c ':text')" 3
check "non-uuid: rows kept"                            "$(q -d bad -c "SELECT count(*) FROM subscriptions")" 2

# a fresh database (tables not there when the migration runs, created UUID by table sync afterwards): the migration is a no-op
q -c "CREATE DATABASE fresh" >/dev/null; q -d fresh -c "$GWFN" >/dev/null
check "fresh: the migration runs on an empty database" "$(q -d fresh < "$MIG" >/dev/null 2>&1; echo $?)" 0
exit $fail
