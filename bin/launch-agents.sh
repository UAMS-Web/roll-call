#!/usr/bin/env bash
# Keeps Horizon (queue worker) and the Laravel scheduler running on a Mac for local development.
# Installs two LaunchAgents that start at login and restart if they stop.
#
#   bin/launch-agents.sh install     write the agents and start them
#   bin/launch-agents.sh uninstall   stop them and remove the agents
#   bin/launch-agents.sh restart     restart both (for example after pulling new code)
#   bin/launch-agents.sh status      show whether they are running
#
# Logs: storage/logs/horizon.launchd.log and storage/logs/scheduler.launchd.log
set -euo pipefail

APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
AGENTS="$HOME/Library/LaunchAgents"
DOMAIN="gui/$(id -u)"
LABELS=(test.roll-call.horizon test.roll-call.scheduler)

php_bin() {
    # The PHP version Herd uses for this site (the floor is 8.4; the site is isolated to 8.5).
    (cd "$APP_DIR" && herd which-php 2>/dev/null | tail -1)
}

write_plist() {
    local label="$1" command="$2" log="$3" php
    php="$(php_bin)"
    if [[ ! -x "$php" ]]; then
        echo "Could not find Herd's PHP for this site (got: $php)." >&2
        exit 1
    fi
    cat > "$AGENTS/$label.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key><string>$label</string>
    <key>ProgramArguments</key>
    <array>
        <string>$php</string>
        <string>artisan</string>
        <string>$command</string>
    </array>
    <key>WorkingDirectory</key><string>$APP_DIR</string>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
    <key>ThrottleInterval</key><integer>10</integer>
    <key>StandardOutPath</key><string>$APP_DIR/storage/logs/$log</string>
    <key>StandardErrorPath</key><string>$APP_DIR/storage/logs/$log</string>
</dict>
</plist>
PLIST
}

case "${1:-status}" in
    install)
        mkdir -p "$AGENTS"
        write_plist test.roll-call.horizon horizon horizon.launchd.log
        write_plist test.roll-call.scheduler schedule:work scheduler.launchd.log
        for label in "${LABELS[@]}"; do
            launchctl bootout "$DOMAIN/$label" 2>/dev/null || true
            launchctl bootstrap "$DOMAIN" "$AGENTS/$label.plist"
        done
        echo "Installed and started. They start again at every login."
        ;;
    uninstall)
        for label in "${LABELS[@]}"; do
            launchctl bootout "$DOMAIN/$label" 2>/dev/null || true
            rm -f "$AGENTS/$label.plist"
        done
        echo "Stopped and removed."
        ;;
    restart)
        for label in "${LABELS[@]}"; do
            launchctl kickstart -k "$DOMAIN/$label"
        done
        echo "Restarted."
        ;;
    status)
        for label in "${LABELS[@]}"; do
            if launchctl print "$DOMAIN/$label" >/dev/null 2>&1; then
                state="$(launchctl print "$DOMAIN/$label" | awk -F'= ' '/^\tstate/ {print $2; exit}')"
                pid="$(launchctl print "$DOMAIN/$label" | awk -F'= ' '/^\tpid/ {print $2; exit}')"
                echo "$label: ${state:-unknown}${pid:+ (pid $pid)}"
            else
                echo "$label: not installed"
            fi
        done
        ;;
    *)
        echo "Usage: $0 install|uninstall|restart|status" >&2
        exit 2
        ;;
esac
