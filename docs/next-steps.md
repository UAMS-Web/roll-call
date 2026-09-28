# What build step 5 needs

Step 5 in CLAUDE.md: signals engine and alerts (SPEC Phase 2); GeoLite2 and known networks; exports with batch hashes; digests.

## Hub

- **Signals engine** (`ComputeSignals`, every 5 minutes): the twelve rules in SPEC section 5 with their default weights, each writing a `signals` row with an evidence sentence. Most inputs already exist: open sessions with IPs, IP classes, and browser families (concurrent_ips, concurrent_agents); login history per identity (new_network, off_hours, dormant_reactivated); failed then successful logins (fail_then_success); logins per IP (ip_many_accounts); application password use (app_password_new_ip); roles per site (broad_admin, privilege_escalation); platform events (platform_change). impossible_travel needs GeoLite2.
- **Scores and badges:** sum of active signal weights over 7 days per identity; thresholds in settings. Fill the Signals column and the Alerts open count that are placeholders today.
- **Sections 4 and 5:** Sessions from multiple IPs and Alerts, with acknowledge, snooze, add note, and "open ticket" (Markdown summary). Acknowledgements are audited.
- **GeoLite2:** a local MaxMind database updated monthly (needs a MaxMind license key), used for residential versus hosting, city, and distance. No per-lookup external calls.
- **Known networks admin screen** for operators, replacing the demo documentation ranges with real ones.
- **Exports:** HIPAA Office export (date range, person or site) as CSV and signed PDF, listing the batch hashes that cover the rows so a reviewer can check nothing was edited. Reviewers never get raw IPs older than 30 days (retention already removes them).
- **Alerts and digests:** email and optional Teams webhook for the immediate alerts in SPEC section 9; daily digest at 07:00 Central; weekly digest. Needs mail settings and the Teams webhook URL.
- **Block list:** SPEC puts the failed-login block list in v1 (the one enforcement). It needs a hub table, a one-click add on Failed logins, and the agent's `class-blocklist.php` reading it through the health response.

## Decisions to get from Brent first

1. Production host for the hub (SPEC section 11, question 1).
2. The BigScoots client IP header, so events stop showing the proxy address.
3. Real known-network ranges.
4. A MaxMind account for GeoLite2.
5. Where alerts go: which mailbox, and whether to use a Teams webhook.
6. Who counts as "Web Services" for the platform_change rule (a list of identities or a role).
