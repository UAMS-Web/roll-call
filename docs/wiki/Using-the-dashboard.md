Times are shown in US Central by default. Every sign-in, page view and button press is written to an audit table. A red banner at the top of every page names anything the hub itself needs fixed, such as alerts that cannot be sent. The site picker narrows every section to one install or one subsite.

| Section | What it answers |
|---|---|
| Logged in | Which WordPress sessions are open now, at installs that are not disabled |
| Active now | Who was active in the last 5 minutes |
| Alerts | Signals of weight 4 or more, listed until acknowledged, with acknowledge and snooze |
| Multiple IPs | People with sessions from different addresses or browsers at once |
| Most logins | Who and which sites log in most over 7, 30 or 90 days |
| Failed logins | Failed attempts by username and by source address |
| Activity | Every event, filterable; the filters are part of the URL |
| Accounts | Never logged in, idle, administrator and application-password lists |
| Site health | Which installs are reporting, and their queue, clock skew, last error and site data not yet processed |
| Reports | Event exports, off-hours activity and digest previews |
| Networks | Labeled address ranges used to classify IPs |
| Block list | Addresses refused at WordPress login |

## Roles

| | Operator | Reviewer | Auditor |
|---|---|---|---|
| All sections | yes | yes | yes |
| Add notes on a person | yes | yes | no |
| Merge and split people | yes | no | no |
| Acknowledge and snooze alerts | yes | no | no |
| Manage networks and the block list | yes | no | no |
| Raw IPs older than 30 days | yes | no | no |
| Exports | yes | yes | no |

Each section in detail, including the signal rules and weights: [dashboard walkthrough](https://github.com/UAMS-Web/roll-call/blob/main/docs/walkthrough.md).
