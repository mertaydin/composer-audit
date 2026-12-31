# fish completion for composer-audit
#
# Installed to /usr/share/fish/vendor_completions.d/composer-audit.fish and
# loaded on demand by fish.
#
# Completes commands, options, directories for --dir, files for --config and
# --report, and project names for --only (comma-separated). Project names come
# from "composer-audit projects --names", honouring --dir and --config already
# typed on the command line.

set -l commands audit update-check fix outdated laravel php run test-email test-webhook projects doctor init status shell-hook digest version help

function __composer_audit_projects
    set -l tokens (commandline -opc)
    set -l extra
    set -l i 2
    while test $i -le (count $tokens)
        switch $tokens[$i]
            case -d --dir --config
                set -l next (math $i + 1)
                if test $next -le (count $tokens)
                    set -a extra $tokens[$i] $tokens[$next]
                end
            case '--dir=*' '--config=*'
                set -a extra $tokens[$i]
        end
        set i (math $i + 1)
    end

    # Comma-separated list: offer the names after what is already typed
    set -l current (commandline -ct | string replace -r -- '^--only=' '')
    set -l prefix (string match -r -- '^.*,' $current; or echo '')
    set -l chosen (string split , -- (string lower -- "$prefix"))

    for name in ($tokens[1] projects --names --no-color $extra 2>/dev/null)
        contains -- (string lower -- $name) $chosen; or echo "$prefix$name"
    end
end

complete -c composer-audit -f

# Commands (only as the first word that is not an option)
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a audit -d 'composer audit + npm audit + update check'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a update-check -d 'Are updates available?'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a fix -d 'How to fix the composer advisories'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a outdated -d 'Outdated direct dependencies'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a laravel -d 'Laravel versions and support status'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a php -d 'PHP constraint and installed PHP'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a run -d 'Interactive mode'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a test-email -d 'Send a test email'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a test-webhook -d 'Send a test message to WEBHOOK_URL'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a projects -d 'List discovered projects'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a doctor -d 'Check the installation and settings'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a init -d 'First-time setup'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a status -d 'Result of the last audit run'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a shell-hook -d 'Bash code for the terminal status'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a digest -d 'Summary of the last days'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a version -d 'Show the version'
complete -c composer-audit -n "not __fish_seen_subcommand_from $commands" -a help -d 'Show the help'

# Options
complete -c composer-audit -s d -l dir -x -a '(__fish_complete_directories)' -d 'Directory containing the projects'
complete -c composer-audit -l only -x -a '(__composer_audit_projects)' -d 'Only these projects'
complete -c composer-audit -l favorites -d 'Only favorite projects'
complete -c composer-audit -s j -l jobs -x -a '1 2 4 8' -d 'Number of parallel scans'
complete -c composer-audit -l square -d 'Side-by-side tiles'
complete -c composer-audit -l report -r -F -d 'Save a report (.md .csv .json .html)'
complete -c composer-audit -l notify -d 'Notify if issues are found'
complete -c composer-audit -l notify-email -x -d 'Send an email to these addresses'
complete -c composer-audit -l notify-always -d 'Notify even without issues'
complete -c composer-audit -l notify-new -d 'audit: notify only for new vulnerabilities'
complete -c composer-audit -l min-severity -x -a 'low moderate high critical' -d 'Minimum severity'
complete -c composer-audit -l no-npm -d 'Skip npm audit'
complete -c composer-audit -l no-pip -d 'audit: skip pip-audit (Python)'
complete -c composer-audit -l no-go -d 'audit: skip govulncheck (Go)'
complete -c composer-audit -l names -d 'projects: only the names'
complete -c composer-audit -l brief -d 'status: a few lines'
complete -c composer-audit -l history -d 'status: the last runs'
complete -c composer-audit -l watch -d 'status: keep it open, redraw after each run'
complete -c composer-audit -l days -x -a '1 7 14 30' -d 'digest: period in days'
complete -c composer-audit -s y -l yes -d 'Answer yes; fix: apply the changes'
complete -c composer-audit -s q -l quiet -d 'No output, no prompts'
complete -c composer-audit -l config -r -F -d 'Use this config file'
complete -c composer-audit -l no-color -d 'Disable colors'
complete -c composer-audit -s h -l help -d 'Show the help'
complete -c composer-audit -s V -l version -d 'Show the version'
