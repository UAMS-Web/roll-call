Written against v0.7.0.

- [Signature rejected (401)](#signature-rejected-401)
- [No response from the hub](#no-response-from-the-hub)
- [Hub answers 503](#hub-answers-503)
- [Another Roll Call run holds the lock](#another-roll-call-run-holds-the-lock)
- [An install is red on Site health](#an-install-is-red-on-site-health)

## Signature rejected (401)

`wp roll-call test-hub` reports `Signature rejected (401)`. The install ID is unknown, the install is disabled, or the key does not match. Check `ROLLCALL_INSTALL_KEY` against the hub; issue a new key with `rollcall:install-rotate-key` if it is lost.

## No response from the hub

`No response from the hub:` followed by an error. The WordPress server cannot reach the address in `ROLLCALL_HUB_URL`. Check the address, DNS, the certificate and any firewall between the two.

## Hub answers 503

`ROLLCALL_EMAIL_SALT` or `ROLLCALL_IP_HASH_SALT` is shorter than 32 characters. Set both on the hub. The agent keeps its queued events and retries.

## Another Roll Call run holds the lock

A cron run or another command is shipping. Try again in a minute.

## An install is red on Site health

No health ping arrived for 15 minutes. On the install, run `wp roll-call status` and read the last error, then confirm that server cron is running `wp cron event run --due-now` every minute.
