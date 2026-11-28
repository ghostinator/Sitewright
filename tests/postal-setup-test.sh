#!/bin/sh
# Runs deploy/postal-sendmail-setup.sh against a stub Postal server with a fake pool and Piwigo config. Needs Docker. Usage: tests/postal-setup-test.sh
cd "$(dirname "$0")/.." || exit 1
docker run --rm -v "$PWD":/app -w /app sw-php:8.4 bash tests/postal-setup-inner.sh
