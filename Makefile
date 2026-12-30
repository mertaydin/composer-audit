# Development shortcuts (run inside the Ubuntu VM)
#
#   make lint                 PHP syntax check
#   make run ARGS="doctor"    run without installing
#   make deb                  build a .deb under dist/
#   make install              install the built .deb on this machine (sudo)
#   make source               signed source packages for a Launchpad PPA
#                             (DEBFULLNAME, DEBEMAIL; dry run: UNSIGNED=1)

PHP ?= php

.PHONY: lint run deb source install clean

lint:
	@find src -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l >/dev/null && \
	$(PHP) -l bin/composer-audit >/dev/null && \
	bash -n packaging/completion/composer-audit && \
	{ ! command -v zsh >/dev/null || zsh -n packaging/completion/_composer-audit; } && \
	{ ! command -v fish >/dev/null || fish -n packaging/completion/composer-audit.fish; } && \
	$(PHP) -r 'exit(parse_ini_file("packaging/config.ini", true, INI_SCANNER_RAW) === false ? 1 : 0);' && \
	grep -q "\"composer\\\\-audit $$(tr -d '[:space:]' < VERSION)\"" packaging/composer-audit.1 || \
	  { echo "packaging/composer-audit.1: .TH version does not match VERSION" >&2; exit 1; } && \
	echo "✓ syntax OK"

run:
	@$(PHP) bin/composer-audit $(ARGS)

deb:
	@bash packaging/build-deb.sh

source:
	@bash packaging/build-source.sh

install: deb
	sudo apt install -y ./dist/composer-audit_$$(tr -d '[:space:]' < VERSION)_all.deb

clean:
	rm -rf build dist
