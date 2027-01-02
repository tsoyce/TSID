#!/usr/bin/env bash
# Провалы — аннотацией: она видна на странице прогона сразу, без раскрытия логов,
# и читается через открытый API (логи — только со входом). Строка — шаг батареи
# и то, что в нём упало.
# Использование: report-fails.sh <лог батареи> <заголовок>
set -u
log="$1"; title="$2"; fails="$(mktemp)"
[ -f "$log" ] || exit 0
awk '/^── .* ──$/ {step=$0} /✗|ПРОВАЛ:|не поднялся|Parse error|Fatal error/ {print step " " $0}' "$log" | head -40 > "$fails"
[ -s "$fails" ] || tail -40 "$log" > "$fails"
msg=$(sed 's/%/%25/g; s/\r//g' "$fails" | awk '{printf "%s%%0A", $0}')
echo "::error title=$title::$msg"
{ echo "## $title"; echo '```'; cat "$fails"; echo '```'; } >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
