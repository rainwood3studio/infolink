#!/bin/bash
# Daily health check (read-only). Prints exactly one JSON line as the LAST line of stdout.
# Sent via AWS SSM Run Command as: nice -n 19 ionice -c3 bash -s  (see HealthOutputParser for the shape).
# Never writes, installs or restarts anything. Every section is independent: on any failure it yields null.
# Works with bash 4+, GNU coreutils, and mawk/gawk (no gawk-only features).

export LC_ALL=C
export PATH="$PATH:/usr/local/sbin:/usr/local/bin:/usr/sbin:/sbin"

# JSON string escaper for awk programs: ASCII-only, no control chars, escapes backslash and quote.
JESC='function jesc(s,  i, c, r) {
  gsub(/[^\040-\176]/, "?", s)
  r = ""
  for (i = 1; i <= length(s); i++) {
    c = substr(s, i, 1)
    if (c == "\\") r = r "\\\\"
    else if (c == "\"") r = r "\\\""
    else r = r c
  }
  return r
}'

have() { command -v "$1" >/dev/null 2>&1; }

# Global time budget: SSM kills the run at 60s (executionTimeout), so everything must finish before ~50s.
START=$(date +%s)
BUDGET=50      # hard cap for any single command (clamped to what is left)
DEADLINE=40    # a section that starts after this many seconds yields null
elapsed() { echo $(($(date +%s) - START)); }

# Run with a time limit (clamped to the remaining budget) when `timeout` exists.
tmo() {
  local secs=$1 left
  shift
  left=$((BUDGET - $(elapsed)))
  [ "$left" -ge 1 ] || return 124
  [ "$secs" -gt "$left" ] && secs=$left
  if have timeout; then timeout "$secs" "$@"; else "$@"; fi
}

# Normalise log lines for grouping: mask secrets, strip digits/PIDs, squeeze spaces, cap at 200 chars.
# Masking runs BEFORE digits are stripped, else a long hex token shrinks below what the server-side redactor catches.
# mawk-safe: no {n,} intervals (the 24-char run is spelled out), no IGNORECASE (match on tolower), no backrefs.
normalize() {
  awk '
  BEGIN {
    q = "\047"
    tok = ""
    for (i = 0; i < 24; i++) tok = tok "[A-Za-z0-9+/=_-]"
    tok = tok "[A-Za-z0-9+/=_-]*"
    kv = "(secret|password|passwd|token|key|authorization|jwt)[\"" q "]?[ \t]*[=:][ \t]*[\"" q "]?[^\"" q " \t,}]+"
  }
  {
    gsub(/[^\040-\176]/, "?")
    gsub(tok, "***")
    s = $0; out = ""
    while (match(tolower(s), kv)) {
      st = RSTART; len = RLENGTH
      match(tolower(substr(s, st, len)), /^(secret|password|passwd|token|key|authorization|jwt)/)
      out = out substr(s, 1, st - 1) substr(s, st, RLENGTH) "=***"
      s = substr(s, st + len)
    }
    $0 = out s
    gsub(/[0-9]+/, ""); gsub(/[ ]+/, " "); sub(/^ /, ""); print substr($0, 1, 200)
  }'
}

# stdin: one key per line (empty line = counted but ungrouped). stdout: "<total>\t[{"<field>":"..","n":N},...]" (top 5)
topjson() {
  awk -v f="$1" "$JESC"'
  { total++; if ($0 == "") next; c[$0]++ }
  END {
    printf "%d\t[", total + 0
    first = 1
    for (k = 0; k < 5; k++) {
      best = ""; bn = 0
      for (key in c) if (c[key] > bn || (c[key] == bn && key < best)) { best = key; bn = c[key] }
      if (bn == 0) break
      printf "%s{\"%s\":\"%s\",\"n\":%d}", (first ? "" : ","), f, jesc(best), bn
      first = 0
      delete c[best]
    }
    printf "]\n"
  }'
}

# Journal helpers -------------------------------------------------------------------------------------------------
# Probed once (JOURNAL_OK=1/0) in main.
JOURNAL_OK=0
journal_ok() { [ "$JOURNAL_OK" = 1 ]; }
journal_probe() { have journalctl && tmo 5 journalctl --no-pager -n 1 -q -o cat >/dev/null 2>&1 && JOURNAL_OK=1; }
# $1 = optional grep -E prefilter (keeps memory bounded); remaining args go to journalctl.
jc() {
  local filter=$1
  shift
  if [ -n "$filter" ]; then
    tmo 12 journalctl --no-pager -q -o cat --since "24 hours ago" "$@" 2>/dev/null | grep -v '^-- ' | grep -E "$filter" | head -c 3000000
  else
    tmo 12 journalctl --no-pager -q -o cat --since "24 hours ago" "$@" 2>/dev/null | grep -v '^-- ' | head -c 3000000
  fi
}

KLOG=""
SSHLOG=""

sec_journal_err() {
  journal_ok || return 1
  local res
  res=$(jc "" -p err | normalize | topjson msg) || return 1
  printf '{"count":%s,"top":%s}' "${res%%$'\t'*}" "${res#*$'\t'}"
}

sec_oom() {
  [ -n "$KLOG" ] || { journal_ok && printf '{"count":0,"procs":[]}' && return 0; return 1; }
  printf '%s\n' "$KLOG" | grep -E 'Out of memory|oom-kill|Killed process' | awk "$JESC"'
    /Killed process/ {
      kills++
      s = $0; i = index(s, "Killed process ")
      s = substr(s, i + 15); sub(/^[0-9]+ \(/, "", s); sub(/\).*/, "", s)
      if (s != "" && !(s in seen) && np < 5) { seen[s] = 1; procs[++np] = s }
      next
    }
    /Out of memory/ { oomlines++ }
    END {
      n = kills; if (n == 0) n = oomlines
      printf "{\"count\":%d,\"procs\":[", n + 0
      for (i = 1; i <= np; i++) printf "%s\"%s\"", (i > 1 ? "," : ""), jesc(substr(procs[i], 1, 100))
      printf "]}"
    }'
}

sec_kernel_err() {
  journal_ok || return 1
  printf '%s\n' "$KLOG" | grep -E 'I/O error|EXT4-fs error|EXT4-fs \(.*\): .*error|XFS.*([Ee]rror|[Cc]orruption)|segfault|blocked for more than|hung task' | awk "$JESC"'
    { total++
      raw = $0; gsub(/[^\040-\176]/, "?", raw); raw = substr(raw, 1, 200)
      key = raw; gsub(/[0-9]+/, "", key)
      if (!(key in seen) && ns < 5) { seen[key] = 1; samples[++ns] = raw }
    }
    END {
      printf "{\"count\":%d,\"samples\":[", total + 0
      for (i = 1; i <= ns; i++) printf "%s\"%s\"", (i > 1 ? "," : ""), jesc(samples[i])
      printf "]}"
    }'
}

sec_ssh_fail() {
  journal_ok || return 1
  local res
  res=$(printf '%s\n' "$SSHLOG" | grep -E 'Failed password|Invalid user|authentication failure' | awk '
    { ip = ""
      for (i = 1; i <= NF; i++) {
        if ($i == "from" && $(i + 1) ~ /^[0-9a-fA-F:.]+$/) { ip = $(i + 1); break }
        if ($i ~ /^rhost=/) { ip = substr($i, 7); if (ip ~ /^[0-9a-fA-F:.]+$/) break; ip = "" }
      }
      print ip
    }' | topjson ip) || return 1
  printf '{"count":%s,"top_ips":%s}' "${res%%$'\t'*}" "${res#*$'\t'}"
}

sec_ssh_login() {
  journal_ok || return 1
  printf '%s\n' "$SSHLOG" | grep -E 'Accepted (publickey|password) for ' | awk "$JESC"'
    { for (i = 1; i <= NF; i++) if ($i == "Accepted" && $(i + 2) == "for" && $(i + 4) == "from") {
        c[$(i + 3) "\t" $(i + 5)]++; break } }
    END {
      printf "["
      first = 1
      for (k = 0; k < 10; k++) {
        best = ""; bn = 0
        for (key in c) if (c[key] > bn || (c[key] == bn && key < best)) { best = key; bn = c[key] }
        if (bn == 0) break
        split(best, p, "\t")
        printf "%s{\"user\":\"%s\",\"ip\":\"%s\",\"n\":%d}", (first ? "" : ","), jesc(substr(p[1], 1, 64)), jesc(substr(p[2], 1, 64)), bn
        first = 0
        delete c[best]
      }
      printf "]"
    }'
}

sec_docker() {
  have docker || return 1
  tmo 5 docker info >/dev/null 2>&1 || return 1
  local ps
  ps=$(tmo 5 docker ps -a --format '{{.Names}}	{{.State}}	{{.Status}}' 2>/dev/null) || return 1
  [ -n "$ps" ] || { printf '[]'; return 0; }
  # One stdin stream, tagged lines: E<TAB>name<TAB>exitCode (die events, may be empty) then P<TAB>... (ps rows).
  {
    tmo 8 docker events --since 24h --until "$(date +%s)" --filter event=die --format '{{.Actor.Attributes.name}}	{{.Actor.Attributes.exitCode}}' 2>/dev/null | sed 's/^/E\t/'
    printf '%s\n' "$ps" | sed 's/^/P\t/'
  } | awk "$JESC"'
    BEGIN { FS = "\t" }
    # Exit 0 / 137 (SIGKILL) / 143 (SIGTERM) are deploys and restarts, not crashes; a missing exit code still counts.
    $1 == "E" { if ($3 != "0" && $3 != "137" && $3 != "143") dies[$2]++; next }
    $1 == "P" {
      name = $2; st = tolower($3); status = $4
      h = ""
      if (status ~ /\(unhealthy\)/) h = "unhealthy"
      else if (status ~ /\(healthy\)/) h = "healthy"
      else if (status ~ /\(health: starting\)/) h = "starting"
      if (++cnt > 40) next
      printf "%s{\"name\":\"%s\",\"state\":\"%s\",\"health\":%s,\"dies\":%d}", (cnt > 1 ? "," : "["), jesc(substr(name, 1, 100)), jesc(substr(st, 1, 30)), (h == "" ? "null" : "\"" h "\""), dies[name] + 0
    }
    END { printf "%s", (cnt > 0 ? "]" : "[]") }'
}

sec_nginx_5xx() {
  [ -d /var/log/nginx ] || return 1
  local cutoff files=()
  cutoff=$(date -d '24 hours ago' +%Y%m%d%H%M 2>/dev/null) || return 1
  while IFS= read -r f; do files+=("$f"); done < <(find /var/log/nginx -maxdepth 1 -type f \( -name 'access*.log' -o -name 'access*.log.1' \) -mmin -1500 2>/dev/null)
  local res
  if [ ${#files[@]} -eq 0 ]; then
    printf '{"count":0,"top_uris":[]}'
    return 0
  fi
  res=$(tmo 10 awk -v cutoff="$cutoff" '
    BEGIN { months = "JanFebMarAprMayJunJulAugSepOctNovDec" }
    {
      i = index($0, "["); if (i == 0) next
      ts = substr($0, i + 1, 20)
      m = (index(months, substr(ts, 4, 3)) + 2) / 3
      key = substr(ts, 8, 4) sprintf("%02d", m) substr(ts, 1, 2) substr(ts, 13, 2) substr(ts, 16, 2)
      if ((key "") < (cutoff "")) next
      split($0, q, "\"")
      split(q[3], sp, " ")
      if (sp[1] !~ /^5[0-9][0-9]$/) next
      split(q[2], rq, " ")
      uri = rq[2]; sub(/\?.*/, "", uri)
      print substr(uri, 1, 200)
    }' "${files[@]}" 2>/dev/null | topjson uri) || return 1
  printf '{"count":%s,"top_uris":%s}' "${res%%$'\t'*}" "${res#*$'\t'}"
}

sec_failed_units() {
  have systemctl || return 1
  tmo 5 systemctl --failed --no-legend --plain --no-pager 2>/dev/null | awk "$JESC"'
    { u = $1; if (u == "●" || u == "*" || u ~ /[^\040-\176]/) u = $2; if (u == "" || u !~ /\./) next
      printf "%s\"%s\"", (n++ ? "," : "["), jesc(substr(u, 1, 100)) }
    END { printf "%s", (n ? "]" : "[]") }'
}

sec_reboot_required() {
  local now mt days rc
  if [ -e /var/run/reboot-required ]; then
    now=$(date +%s)
    mt=$(stat -c %Y /var/run/reboot-required 2>/dev/null) || mt=""
    if [ -n "$mt" ]; then
      days=$(((now - mt) / 86400))
      [ "$days" -lt 0 ] && days=0
      printf '{"required":true,"since_days":%d}' "$days"
    else
      printf '{"required":true,"since_days":null}'
    fi
  elif [ -e /etc/debian_version ]; then
    printf '{"required":false,"since_days":null}'
  elif have rpm; then
    # Amazon Linux: newest installed kernel vs the running one (needs-restarting can write dnf logs, so not used).
    local newest ver itime run
    newest=$(tmo 5 rpm -q kernel --qf '%{INSTALLTIME} %{VERSION}-%{RELEASE}.%{ARCH}\n' 2>/dev/null | sort -rn | head -1)
    [ -n "$newest" ] || return 1
    itime=${newest%% *}
    ver=${newest#* }
    run=$(uname -r)
    case "$itime" in '' | *[!0-9]*) return 1 ;; esac
    if [ "$ver" = "$run" ]; then
      printf '{"required":false,"since_days":null}'
    else
      days=$((($(date +%s) - itime) / 86400))
      [ "$days" -lt 0 ] && days=0
      printf '{"required":true,"since_days":%d}' "$days"
    fi
  else
    return 1
  fi
}

sec_snapshot() {
  [ -r /proc/uptime ] && [ -r /proc/loadavg ] && [ -r /proc/meminfo ] || return 1
  local up load mem
  up=$(awk '{ printf "%.2f", $1 / 86400 }' /proc/uptime) || return 1
  load=$(awk '{ printf "%.2f,%.2f,%.2f", $1, $2, $3 }' /proc/loadavg) || return 1
  mem=$(awk '
    /^MemTotal:/ { t = $2 } /^MemAvailable:/ { a = $2; ha = 1 } /^MemFree:/ { f = $2 }
    /^Buffers:/ { b = $2 } /^Cached:/ { c = $2 } /^SwapTotal:/ { st = $2 } /^SwapFree:/ { sf = $2 }
    END {
      if (t <= 0) exit 1
      if (!ha) a = f + b + c
      sp = (st > 0) ? (st - sf) * 100 / st : 0
      printf "%.1f,%.1f", (t - a) * 100 / t, sp
    }' /proc/meminfo) || return 1
  printf '{"uptime_days":%s,"load":[%s],"mem_pct":%s,"swap_pct":%s}' "$up" "$load" "${mem%%,*}" "${mem#*,}"
}

# Run a section; print its JSON or null. A failing or empty section never breaks the rest.
run() {
  local out
  [ "$(elapsed)" -lt "$DEADLINE" ] || { printf 'null'; return 0; }
  out=$("$@" 2>/dev/null) || { printf 'null'; return 0; }
  [ -n "$out" ] && printf '%s' "$out" || printf 'null'
}

main() {
  exec 2>/dev/null
  journal_probe
  if journal_ok; then
    KLOG=$(jc 'Out of memory|oom-kill|Killed process|I/O error|EXT4-fs|XFS|segfault|blocked for more than|hung task' -k)
    SSHLOG=$(jc 'Failed password|Invalid user|authentication failure|Accepted ' -u ssh -u sshd)
  fi
  printf '{"journal_err":%s,"oom":%s,"kernel_err":%s,"ssh_fail":%s,"ssh_login":%s,"docker":%s,"nginx_5xx":%s,"failed_units":%s,"reboot_required":%s,"snapshot":%s}\n' \
    "$(run sec_journal_err)" "$(run sec_oom)" "$(run sec_kernel_err)" "$(run sec_ssh_fail)" "$(run sec_ssh_login)" \
    "$(run sec_docker)" "$(run sec_nginx_5xx)" "$(run sec_failed_units)" "$(run sec_reboot_required)" "$(run sec_snapshot)"
}

# stdin is closed for everything: when piped as `bash -s`, no command may swallow the rest of the script.
main </dev/null
