# Inventaire des licences open source

<!-- Fichier généré par `node scripts/license-inventory.mjs --write`. Ne pas modifier à la main. -->

Dépendances verrouillées par `composer.lock` et `package-lock.json`, avec
la licence que chacune déclare. Le choix de licence et la conformité LGPL
sont expliqués dans [OPEN_SOURCE.md](OPEN_SOURCE.md).

## Synthèse

| Écosystème | Périmètre | Paquets |
| --- | --- | --- |
| composer | production | 161 |
| composer | développement | 35 |
| npm | production | 122 |
| npm | développement | 225 |

| Licence déclarée | Production | Développement |
| --- | --- | --- |
| 0BSD | 1 | 1 |
| Apache-2.0 | 12 | 7 |
| BSD-2-Clause | 0 | 2 |
| BSD-3-Clause | 15 | 30 |
| BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only | 3 | 0 |
| BlueOak-1.0.0 | 0 | 1 |
| CC-BY-4.0 | 0 | 1 |
| CC0-1.0 | 0 | 1 |
| ISC | 9 | 8 |
| LGPL-3.0 | 1 | 0 |
| LGPL-3.0-only | 1 | 0 |
| LGPL-3.0-or-later | 0 | 1 |
| MIT | 235 | 194 |
| MIT-0 | 0 | 2 |
| MPL-2.0 | 0 | 12 |
| Python-2.0 | 1 | 0 |
| proprietary | 5 | 0 |

## Licences à surveiller

Tout ce qui n'est pas une licence permissive simple : GPL, LGPL, MPL,
multi-licences, licences de données, paquets internes, licence absente.

| Paquet | Version | Écosystème | Périmètre | Licence | Examen |
| --- | --- | --- | --- | --- | --- |
| avatawork/ax-brain | 0.1.16 | composer | production | proprietary | paquet interne du dépôt (packages/) |
| avatawork/composer | 1.2.0 | composer | production | proprietary | paquet interne du dépôt (packages/) |
| avatawork/default | 2.1.0 | composer | production | proprietary | paquet interne du dépôt (packages/) |
| avatawork/loops | 1.0.0 | composer | production | proprietary | paquet interne du dépôt (packages/) |
| avatawork/paystack | 3.0.2 | composer | production | proprietary | paquet interne du dépôt (packages/) |
| nette/php-generator | v4.2.5 | composer | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only | multi-licence : BSD-3-Clause retenue, voir OPEN_SOURCE.md |
| nette/schema | v1.4.0 | composer | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only | multi-licence : BSD-3-Clause retenue, voir OPEN_SOURCE.md |
| nette/utils | v4.1.6 | composer | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only | multi-licence : BSD-3-Clause retenue, voir OPEN_SOURCE.md |
| phpcompatibility/php-compatibility | 9.3.5 | composer | développement | LGPL-3.0-or-later | LGPL : outil de développement, absent de la production |
| phpoffice/phpword | 1.4.0 | composer | production | LGPL-3.0-only | LGPL : bibliothèque non modifiée, chargée par Composer, voir OPEN_SOURCE.md |
| smalot/pdfparser | v2.15.0 | composer | production | LGPL-3.0 | LGPL : bibliothèque non modifiée, chargée par Composer, voir OPEN_SOURCE.md |
| argparse | 2.0.1 | npm | production | Python-2.0 | Python-2.0 (licence PSF, permissive) : sert à la seule ligne de commande de remarkable, absent des écrans construits |
| caniuse-lite | 1.0.30001815 | npm | développement | CC-BY-4.0 | CC-BY-4.0 : données, outil de construction, absent de la production |
| lightningcss | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-android-arm64 | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-darwin-arm64 | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-darwin-x64 | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-freebsd-x64 | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-linux-arm-gnueabihf | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-linux-arm64-gnu | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-linux-arm64-musl | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-linux-x64-gnu | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-linux-x64-musl | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-win32-arm64-msvc | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |
| lightningcss-win32-x64-msvc | 1.32.0 | npm | développement | MPL-2.0 | copyleft par fichier : paquets de construction non modifiés, absents de la production |

## Licence lue hors du fichier de verrouillage

| Paquet | Version | Licence | Source |
| --- | --- | --- | --- |
| @ryangjchandler/alpine-tooltip | 2.0.1 | MIT | LICENSE.md of the package |
| @tabler/icons-webfont | 3.53.0 | MIT | LICENSE of the package |

## Paquets PHP (Composer)

| Paquet | Version | Périmètre | Licence |
| --- | --- | --- | --- |
| adbario/php-dot-notation | 3.3.0 | production | MIT |
| avatawork/ax-brain | 0.1.16 | production | proprietary |
| avatawork/composer | 1.2.0 | production | proprietary |
| avatawork/default | 2.1.0 | production | proprietary |
| avatawork/loops | 1.0.0 | production | proprietary |
| avatawork/paystack | 3.0.2 | production | proprietary |
| aws/aws-crt-php | v1.2.7 | production | Apache-2.0 |
| aws/aws-sdk-php | 3.388.12 | production | Apache-2.0 |
| brick/math | 0.18.0 | production | MIT |
| carbonphp/carbon-doctrine-types | 3.2.1 | production | MIT |
| composer/ca-bundle | 1.6.2 | production | MIT |
| composer/class-map-generator | 1.9.1 | production | MIT |
| composer/composer | 2.11.4 | production | MIT |
| composer/metadata-minifier | 1.0.1 | production | MIT |
| composer/pcre | 3.3.2 | production | MIT |
| composer/semver | 3.6.2 | production | MIT |
| composer/spdx-licenses | 1.6.0 | production | MIT |
| composer/xdebug-handler | 3.1.1 | production | MIT |
| dflydev/dot-access-data | v3.0.3 | production | MIT |
| doctrine/collections | 2.3.0 | production | MIT |
| doctrine/dbal | 4.2.3 | production | MIT |
| doctrine/deprecations | 1.2.0 | production | MIT |
| doctrine/event-manager | 2.0.1 | production | MIT |
| doctrine/inflector | 2.0.10 | production | MIT |
| doctrine/instantiator | 2.0.0 | production | MIT |
| doctrine/lexer | 3.0.3 | production | MIT |
| doctrine/migrations | 3.9.0 | production | MIT |
| doctrine/orm | 3.3.3 | production | MIT |
| doctrine/persistence | 4.0.0 | production | MIT |
| egulias/email-validator | 4.0.5 | production | MIT |
| firebase/php-jwt | v7.1.0 | production | BSD-3-Clause |
| gettext/gettext | v5.7.3 | production | MIT |
| gettext/languages | 2.12.1 | production | MIT |
| gettext/php-scanner | v2.0.1 | production | MIT |
| gettext/translator | v1.2.1 | production | MIT |
| giggsey/libphonenumber-for-php-lite | 9.0.5 | production | Apache-2.0 |
| gioni06/gpt3-tokenizer | v1.2.0 | production | Apache-2.0 |
| google/auth | v1.52.0 | production | Apache-2.0 |
| google/cloud-text-to-speech | v1.12.2 | production | Apache-2.0 |
| google/common-protos | 4.14.1 | production | Apache-2.0 |
| google/gax | v1.36.0 | production | BSD-3-Clause |
| google/grpc-gcp | v0.4.1 | production | Apache-2.0 |
| google/longrunning | 0.4.7 | production | Apache-2.0 |
| google/protobuf | v4.33.6 | production | BSD-3-Clause |
| graham-campbell/result-type | v1.2.0 | production | MIT |
| grpc/grpc | 1.85.4 | production | Apache-2.0 |
| guzzlehttp/guzzle | 7.19.1 | production | MIT |
| guzzlehttp/promises | 2.6.2 | production | MIT |
| guzzlehttp/psr7 | 2.13.8 | production | MIT |
| internal/destroy | 1.0.0 | production | BSD-3-Clause |
| internal/promise | 3.4.1 | production | MIT |
| iziphp/autoloader | v1.0.0 | production | MIT |
| iziphp/container | v1.2.0 | production | MIT |
| iziphp/emitter | v1.0.1 | production | MIT |
| iziphp/event-dispatcher | v1.0.0 | production | MIT |
| iziphp/http-message-util | v1.0.0 | production | MIT |
| iziphp/http-response-emitter | v1.0.1 | production | MIT |
| iziphp/http-server-dispatcher | v1.0.1 | production | MIT |
| iziphp/http-server-handler | v1.0.0 | production | MIT |
| iziphp/menv | v2.0.0 | production | MIT |
| iziphp/router | v1.2.1 | production | MIT |
| justinrainbow/json-schema | 6.16.0 | production | MIT |
| kint-php/kint | 5.1.1 | développement | MIT |
| kornrunner/blurhash | v1.2.2 | production | MIT |
| laminas/laminas-diactoros | 3.9.1 | production | BSD-3-Clause |
| league/commonmark | 2.10.13 | production | BSD-3-Clause |
| league/config | v1.2.0 | production | BSD-3-Clause |
| league/flysystem | 3.36.0 | production | MIT |
| league/flysystem-aws-s3-v3 | 3.35.2 | production | MIT |
| league/flysystem-local | 3.35.3 | production | MIT |
| league/mime-type-detection | 1.17.0 | production | MIT |
| maennchen/zipstream-php | 3.1.2 | production | MIT |
| marc-mabe/php-enum | v4.7.2 | production | BSD-3-Clause |
| markbaker/complex | 3.0.2 | production | MIT |
| markbaker/matrix | 3.0.1 | production | MIT |
| mattketmo/email-checker | v2.4.0 | production | MIT |
| monolog/monolog | 3.9.0 | production | MIT |
| mtdowling/jmespath.php | 2.11.0 | production | MIT |
| myclabs/deep-copy | 1.13.4 | développement | MIT |
| nesbot/carbon | 3.15.2 | production | MIT |
| nette/php-generator | v4.2.5 | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only |
| nette/schema | v1.4.0 | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only |
| nette/utils | v4.1.6 | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only |
| nikic/php-parser | v5.9.0 | production | BSD-3-Clause |
| pdepend/pdepend | 2.16.2 | développement | BSD-3-Clause |
| phar-io/manifest | 2.0.4 | développement | BSD-3-Clause |
| phar-io/version | 3.2.1 | développement | BSD-3-Clause |
| php-http/discovery | 1.20.0 | production | MIT |
| php-http/multipart-stream-builder | 1.4.2 | production | MIT |
| phpcompatibility/php-compatibility | 9.3.5 | développement | LGPL-3.0-or-later |
| phpmd/phpmd | 2.15.0 | développement | BSD-3-Clause |
| phpoffice/math | 0.3.0 | production | MIT |
| phpoffice/phpspreadsheet | 5.10.0 | production | MIT |
| phpoffice/phpword | 1.4.0 | production | LGPL-3.0-only |
| phpoption/phpoption | 1.10.0 | production | Apache-2.0 |
| phpstan/phpstan | 1.12.26 | développement | MIT |
| phpunit/php-code-coverage | 9.2.32 | développement | BSD-3-Clause |
| phpunit/php-file-iterator | 3.0.6 | développement | BSD-3-Clause |
| phpunit/php-invoker | 3.1.1 | développement | BSD-3-Clause |
| phpunit/php-text-template | 2.0.4 | développement | BSD-3-Clause |
| phpunit/php-timer | 5.0.3 | développement | BSD-3-Clause |
| phpunit/phpunit | 9.6.35 | développement | BSD-3-Clause |
| psr/cache | 3.0.0 | production | MIT |
| psr/clock | 1.0.0 | production | MIT |
| psr/container | 2.0.2 | production | MIT |
| psr/event-dispatcher | 1.0.0 | production | MIT |
| psr/http-client | 1.0.3 | production | MIT |
| psr/http-factory | 1.1.0 | production | MIT |
| psr/http-message | 2.0 | production | MIT |
| psr/http-server-handler | 1.0.2 | production | MIT |
| psr/http-server-middleware | 1.0.2 | production | MIT |
| psr/log | 3.0.2 | production | MIT |
| psr/simple-cache | 3.0.0 | production | MIT |
| ralouphie/getallheaders | 3.0.3 | production | MIT |
| ramsey/collection | 2.1.1 | production | MIT |
| ramsey/uuid | 4.9.3 | production | MIT |
| ramsey/uuid-doctrine | 2.1.0 | production | MIT |
| roadrunner-php/roadrunner-api-dto | v1.14.1 | production | MIT |
| roadrunner-php/version-checker | v1.1.0 | production | MIT |
| sebastian/cli-parser | 1.0.2 | développement | BSD-3-Clause |
| sebastian/code-unit | 1.0.8 | développement | BSD-3-Clause |
| sebastian/code-unit-reverse-lookup | 2.0.3 | développement | BSD-3-Clause |
| sebastian/comparator | 4.0.10 | développement | BSD-3-Clause |
| sebastian/complexity | 2.0.3 | développement | BSD-3-Clause |
| sebastian/diff | 4.0.6 | développement | BSD-3-Clause |
| sebastian/environment | 5.1.5 | développement | BSD-3-Clause |
| sebastian/exporter | 4.0.8 | développement | BSD-3-Clause |
| sebastian/global-state | 5.0.8 | développement | BSD-3-Clause |
| sebastian/lines-of-code | 1.0.4 | développement | BSD-3-Clause |
| sebastian/object-enumerator | 4.0.4 | développement | BSD-3-Clause |
| sebastian/object-reflector | 2.0.4 | développement | BSD-3-Clause |
| sebastian/recursion-context | 4.0.5 | développement | BSD-3-Clause |
| sebastian/resource-operations | 3.0.4 | développement | BSD-3-Clause |
| sebastian/type | 3.2.1 | développement | BSD-3-Clause |
| sebastian/version | 3.0.2 | développement | BSD-3-Clause |
| seld/jsonlint | 1.12.4 | production | MIT |
| seld/phar-utils | 1.2.3 | production | MIT |
| seld/signal-handler | 2.0.2 | production | MIT |
| smalot/pdfparser | v2.15.0 | production | LGPL-3.0 |
| somnambulist/validation | 1.12.2 | production | MIT |
| spiral/attributes | v3.1.8 | production | MIT |
| spiral/core | 3.17.1 | production | MIT |
| spiral/goridge | 4.2.2 | production | MIT |
| spiral/hmvc | 3.17.1 | production | MIT |
| spiral/interceptors | 3.17.1 | production | MIT |
| spiral/logger | 3.17.1 | production | MIT |
| spiral/roadrunner | v2025.1.15 | production | MIT |
| spiral/roadrunner-cli | v2.7.2 | production | MIT |
| spiral/roadrunner-kv | v4.3.1 | production | MIT |
| spiral/roadrunner-worker | v3.6.2 | production | MIT |
| spiral/security | 3.17.1 | production | MIT |
| spiral/tokenizer | 3.17.1 | production | MIT |
| squizlabs/php_codesniffer | 3.13.6 | développement | BSD-3-Clause |
| stripe/stripe-php | v16.6.0 | production | MIT |
| symfony/cache | v7.4.27 | production | MIT |
| symfony/cache-contracts | v3.8.1 | production | MIT |
| symfony/clock | v7.4.21 | production | MIT |
| symfony/config | v7.4.27 | développement | MIT |
| symfony/console | v7.4.27 | production | MIT |
| symfony/dependency-injection | v7.4.27 | développement | MIT |
| symfony/deprecation-contracts | v3.8.1 | production | MIT |
| symfony/event-dispatcher | v7.4.17 | production | MIT |
| symfony/event-dispatcher-contracts | v3.8.1 | production | MIT |
| symfony/filesystem | v7.4.27 | production | MIT |
| symfony/finder | v7.4.27 | production | MIT |
| symfony/http-client | v7.4.27 | production | MIT |
| symfony/http-client-contracts | v3.8.1 | production | MIT |
| symfony/intl | v7.4.27 | production | MIT |
| symfony/mailer | v7.4.27 | production | MIT |
| symfony/mime | v7.4.27 | production | MIT |
| symfony/polyfill-ctype | v1.37.0 | production | MIT |
| symfony/polyfill-intl-grapheme | v1.44.1 | production | MIT |
| symfony/polyfill-intl-idn | v1.43.0 | production | MIT |
| symfony/polyfill-intl-normalizer | v1.43.0 | production | MIT |
| symfony/polyfill-mbstring | v1.44.1 | production | MIT |
| symfony/polyfill-php73 | v1.37.0 | production | MIT |
| symfony/polyfill-php80 | v1.43.0 | production | MIT |
| symfony/polyfill-php81 | v1.38.1 | production | MIT |
| symfony/polyfill-php83 | v1.44.1 | production | MIT |
| symfony/polyfill-php84 | v1.43.0 | production | MIT |
| symfony/polyfill-time | v1.42.0 | production | MIT |
| symfony/process | v7.4.27 | production | MIT |
| symfony/service-contracts | v3.8.1 | production | MIT |
| symfony/stopwatch | v7.4.25 | production | MIT |
| symfony/string | v7.4.27 | production | MIT |
| symfony/translation | v7.4.27 | production | MIT |
| symfony/translation-contracts | v3.8.1 | production | MIT |
| symfony/var-dumper | v6.4.51 | développement | MIT |
| symfony/var-exporter | v7.4.27 | production | MIT |
| symfony/yaml | v7.4.27 | production | MIT |
| temporal/sdk | v2.17.1 | production | MIT |
| theseer/tokenizer | 1.2.3 | développement | BSD-3-Clause |
| twig/intl-extra | v3.32.0 | production | MIT |
| twig/markdown-extra | v3.31.1 | production | MIT |
| twig/twig | v3.32.1 | production | BSD-3-Clause |
| vlucas/phpdotenv | v5.8.1 | production | BSD-3-Clause |

## Paquets JavaScript (npm)

| Paquet | Version | Périmètre | Licence |
| --- | --- | --- | --- |
| @alpinejs/mask | 3.17.5 | production | MIT |
| @alpinejs/sort | 3.17.5 | production | MIT |
| @asamuzakjp/css-color | 5.1.11 | développement | MIT |
| @asamuzakjp/dom-selector | 7.1.1 | développement | MIT |
| @asamuzakjp/generational-cache | 1.0.1 | développement | MIT |
| @asamuzakjp/nwsapi | 2.3.9 | développement | MIT |
| @babel/code-frame | 7.29.7 | développement | MIT |
| @babel/compat-data | 7.29.7 | développement | MIT |
| @babel/core | 7.29.7 | développement | MIT |
| @babel/generator | 7.29.7 | développement | MIT |
| @babel/helper-compilation-targets | 7.29.7 | développement | MIT |
| @babel/helper-globals | 7.29.7 | développement | MIT |
| @babel/helper-module-imports | 7.29.7 | développement | MIT |
| @babel/helper-module-transforms | 7.29.7 | développement | MIT |
| @babel/helper-plugin-utils | 7.29.7 | développement | MIT |
| @babel/helper-string-parser | 7.29.7 | développement | MIT |
| @babel/helper-validator-identifier | 7.29.7 | développement | MIT |
| @babel/helper-validator-option | 7.29.7 | développement | MIT |
| @babel/helpers | 7.29.7 | développement | MIT |
| @babel/parser | 7.29.7 | développement | MIT |
| @babel/plugin-transform-react-jsx-self | 7.29.7 | développement | MIT |
| @babel/plugin-transform-react-jsx-source | 7.29.7 | développement | MIT |
| @babel/template | 7.29.7 | développement | MIT |
| @babel/traverse | 7.29.7 | développement | MIT |
| @babel/types | 7.29.7 | développement | MIT |
| @braintree/browser-detection | 2.1.1 | production | MIT |
| @bramus/specificity | 2.4.2 | développement | MIT |
| @csstools/color-helpers | 6.1.2 | développement | MIT-0 |
| @csstools/css-calc | 3.4.1 | développement | MIT |
| @csstools/css-color-parser | 4.2.4 | développement | MIT |
| @csstools/css-parser-algorithms | 4.0.1 | développement | MIT |
| @csstools/css-syntax-patches-for-csstree | 1.1.14 | développement | MIT-0 |
| @csstools/css-tokenizer | 4.0.2 | développement | MIT |
| @emnapi/core | 1.11.1 | développement | MIT |
| @emnapi/runtime | 1.11.1 | développement | MIT |
| @emnapi/wasi-threads | 1.2.2 | développement | MIT |
| @esbuild/aix-ppc64 | 0.25.12 | développement | MIT |
| @esbuild/android-arm | 0.25.12 | développement | MIT |
| @esbuild/android-arm64 | 0.25.12 | développement | MIT |
| @esbuild/android-x64 | 0.25.12 | développement | MIT |
| @esbuild/darwin-arm64 | 0.25.12 | développement | MIT |
| @esbuild/darwin-x64 | 0.25.12 | développement | MIT |
| @esbuild/freebsd-arm64 | 0.25.12 | développement | MIT |
| @esbuild/freebsd-x64 | 0.25.12 | développement | MIT |
| @esbuild/linux-arm | 0.25.12 | développement | MIT |
| @esbuild/linux-arm64 | 0.25.12 | développement | MIT |
| @esbuild/linux-ia32 | 0.25.12 | développement | MIT |
| @esbuild/linux-loong64 | 0.25.12 | développement | MIT |
| @esbuild/linux-mips64el | 0.25.12 | développement | MIT |
| @esbuild/linux-ppc64 | 0.25.12 | développement | MIT |
| @esbuild/linux-riscv64 | 0.25.12 | développement | MIT |
| @esbuild/linux-s390x | 0.25.12 | développement | MIT |
| @esbuild/linux-x64 | 0.25.12 | développement | MIT |
| @esbuild/netbsd-arm64 | 0.25.12 | développement | MIT |
| @esbuild/netbsd-x64 | 0.25.12 | développement | MIT |
| @esbuild/openbsd-arm64 | 0.25.12 | développement | MIT |
| @esbuild/openbsd-x64 | 0.25.12 | développement | MIT |
| @esbuild/openharmony-arm64 | 0.25.12 | développement | MIT |
| @esbuild/sunos-x64 | 0.25.12 | développement | MIT |
| @esbuild/win32-arm64 | 0.25.12 | développement | MIT |
| @esbuild/win32-ia32 | 0.25.12 | développement | MIT |
| @esbuild/win32-x64 | 0.25.12 | développement | MIT |
| @exodus/bytes | 1.16.0 | développement | MIT |
| @jridgewell/gen-mapping | 0.3.13 | développement | MIT |
| @jridgewell/remapping | 2.3.5 | développement | MIT |
| @jridgewell/resolve-uri | 3.1.2 | développement | MIT |
| @jridgewell/sourcemap-codec | 1.5.5 | développement | MIT |
| @jridgewell/trace-mapping | 0.3.31 | développement | MIT |
| @lexical/clipboard | 0.50.0 | production | MIT |
| @lexical/dragon | 0.50.0 | production | MIT |
| @lexical/extension | 0.50.0 | production | MIT |
| @lexical/history | 0.50.0 | production | MIT |
| @lexical/html | 0.50.0 | production | MIT |
| @lexical/internal | 0.50.0 | production | MIT |
| @lexical/list | 0.50.0 | production | MIT |
| @lexical/plain-text | 0.50.0 | production | MIT |
| @lexical/selection | 0.50.0 | production | MIT |
| @lexical/utils | 0.50.0 | production | MIT |
| @napi-rs/wasm-runtime | 1.1.4 | développement | MIT |
| @playwright/test | 1.61.1 | développement | Apache-2.0 |
| @popperjs/core | 2.11.8 | production | MIT |
| @preact/signals-core | 1.14.4 | production | MIT |
| @rolldown/pluginutils | 1.0.0-rc.3 | développement | MIT |
| @rollup/rollup-android-arm-eabi | 4.62.2 | développement | MIT |
| @rollup/rollup-android-arm64 | 4.62.2 | développement | MIT |
| @rollup/rollup-darwin-arm64 | 4.62.2 | développement | MIT |
| @rollup/rollup-darwin-x64 | 4.62.2 | développement | MIT |
| @rollup/rollup-freebsd-arm64 | 4.62.2 | développement | MIT |
| @rollup/rollup-freebsd-x64 | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-arm-gnueabihf | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-arm-musleabihf | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-arm64-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-arm64-musl | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-loong64-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-loong64-musl | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-ppc64-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-ppc64-musl | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-riscv64-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-riscv64-musl | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-s390x-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-x64-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-linux-x64-musl | 4.62.2 | développement | MIT |
| @rollup/rollup-openbsd-x64 | 4.62.2 | développement | MIT |
| @rollup/rollup-openharmony-arm64 | 4.62.2 | développement | MIT |
| @rollup/rollup-win32-arm64-msvc | 4.62.2 | développement | MIT |
| @rollup/rollup-win32-ia32-msvc | 4.62.2 | développement | MIT |
| @rollup/rollup-win32-x64-gnu | 4.62.2 | développement | MIT |
| @rollup/rollup-win32-x64-msvc | 4.62.2 | développement | MIT |
| @ryangjchandler/alpine-tooltip | 2.0.1 | production | MIT |
| @standard-schema/spec | 1.1.0 | développement | MIT |
| @svgdotjs/svg.draggable.js | 3.0.6 | production | MIT |
| @svgdotjs/svg.filter.js | 3.0.9 | production | MIT |
| @svgdotjs/svg.js | 3.2.5 | production | MIT |
| @svgdotjs/svg.resize.js | 2.0.5 | production | MIT |
| @svgdotjs/svg.select.js | 4.0.3 | production | MIT |
| @tabler/icons | 3.53.0 | production | MIT |
| @tabler/icons-webfont | 3.53.0 | production | MIT |
| @tailwindcss/forms | 0.5.11 | développement | MIT |
| @tailwindcss/node | 4.3.2 | développement | MIT |
| @tailwindcss/oxide | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-android-arm64 | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-darwin-arm64 | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-darwin-x64 | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-freebsd-x64 | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-linux-arm-gnueabihf | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-linux-arm64-gnu | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-linux-arm64-musl | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-linux-x64-gnu | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-linux-x64-musl | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-wasm32-wasi | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-win32-arm64-msvc | 4.3.2 | développement | MIT |
| @tailwindcss/oxide-win32-x64-msvc | 4.3.2 | développement | MIT |
| @tailwindcss/typography | 0.5.20 | développement | MIT |
| @tailwindcss/vite | 4.3.2 | développement | MIT |
| @tiptap/core | 3.35.1 | production | MIT |
| @tiptap/extension-blockquote | 3.35.1 | production | MIT |
| @tiptap/extension-bold | 3.35.1 | production | MIT |
| @tiptap/extension-bullet-list | 3.35.1 | production | MIT |
| @tiptap/extension-code | 3.35.1 | production | MIT |
| @tiptap/extension-code-block | 3.35.1 | production | MIT |
| @tiptap/extension-document | 3.35.1 | production | MIT |
| @tiptap/extension-dropcursor | 3.35.1 | production | MIT |
| @tiptap/extension-gapcursor | 3.35.1 | production | MIT |
| @tiptap/extension-hard-break | 3.35.1 | production | MIT |
| @tiptap/extension-heading | 3.35.1 | production | MIT |
| @tiptap/extension-highlight | 3.35.1 | production | MIT |
| @tiptap/extension-horizontal-rule | 3.35.1 | production | MIT |
| @tiptap/extension-italic | 3.35.1 | production | MIT |
| @tiptap/extension-link | 3.35.1 | production | MIT |
| @tiptap/extension-list | 3.35.1 | production | MIT |
| @tiptap/extension-list-item | 3.35.1 | production | MIT |
| @tiptap/extension-list-keymap | 3.35.1 | production | MIT |
| @tiptap/extension-ordered-list | 3.35.1 | production | MIT |
| @tiptap/extension-paragraph | 3.35.1 | production | MIT |
| @tiptap/extension-strike | 3.35.1 | production | MIT |
| @tiptap/extension-table | 3.35.1 | production | MIT |
| @tiptap/extension-text | 3.35.1 | production | MIT |
| @tiptap/extension-underline | 3.35.1 | production | MIT |
| @tiptap/extensions | 3.35.1 | production | MIT |
| @tiptap/pm | 3.35.1 | production | MIT |
| @tiptap/starter-kit | 3.35.1 | production | MIT |
| @tybys/wasm-util | 0.10.2 | développement | MIT |
| @types/babel__core | 7.20.5 | développement | MIT |
| @types/babel__generator | 7.27.0 | développement | MIT |
| @types/babel__template | 7.4.4 | développement | MIT |
| @types/babel__traverse | 7.28.0 | développement | MIT |
| @types/chai | 5.2.3 | développement | MIT |
| @types/d3-color | 3.1.3 | production | MIT |
| @types/d3-drag | 3.0.7 | production | MIT |
| @types/d3-interpolate | 3.0.4 | production | MIT |
| @types/d3-selection | 3.0.11 | production | MIT |
| @types/d3-transition | 3.0.9 | production | MIT |
| @types/d3-zoom | 3.0.8 | production | MIT |
| @types/deep-eql | 4.0.2 | développement | MIT |
| @types/estree | 1.0.9 | développement | MIT |
| @types/trusted-types | 2.0.7 | production | MIT |
| @vitejs/plugin-react | 5.2.0 | développement | MIT |
| @vitest/expect | 4.1.12 | développement | MIT |
| @vitest/mocker | 4.1.12 | développement | MIT |
| @vitest/pretty-format | 4.1.12 | développement | MIT |
| @vitest/runner | 4.1.12 | développement | MIT |
| @vitest/snapshot | 4.1.12 | développement | MIT |
| @vitest/spy | 4.1.12 | développement | MIT |
| @vitest/utils | 4.1.12 | développement | MIT |
| @vue/reactivity | 3.5.46 | production | MIT |
| @vue/shared | 3.5.46 | production | MIT |
| @xyflow/react | 12.11.2 | production | MIT |
| @xyflow/system | 0.0.79 | production | MIT |
| @yr/monotone-cubic-spline | 1.0.3 | production | MIT |
| alpinejs | 3.17.5 | production | MIT |
| apexcharts | 4.7.0 | production | MIT |
| argparse | 2.0.1 | production | Python-2.0 |
| assertion-error | 2.0.1 | développement | MIT |
| autolinker | 3.16.2 | production | MIT |
| baseline-browser-mapping | 2.11.27 | développement | Apache-2.0 |
| bidi-js | 1.1.0 | développement | MIT |
| browserslist | 4.29.3 | développement | MIT |
| caniuse-lite | 1.0.30001815 | développement | CC-BY-4.0 |
| card-validator | 10.0.4 | production | MIT |
| chai | 6.3.0 | développement | MIT |
| classcat | 5.0.5 | production | MIT |
| commander | 15.0.0 | production | MIT |
| convert-source-map | 2.0.0 | développement | MIT |
| credit-card-type | 10.3.0 | production | MIT |
| css-tree | 3.2.1 | développement | MIT |
| cssesc | 3.0.0 | développement | MIT |
| d3-color | 3.1.0 | production | ISC |
| d3-dispatch | 3.0.1 | production | ISC |
| d3-drag | 3.0.0 | production | ISC |
| d3-ease | 3.0.1 | production | BSD-3-Clause |
| d3-interpolate | 3.0.1 | production | ISC |
| d3-selection | 3.0.0 | production | ISC |
| d3-timer | 3.0.1 | production | ISC |
| d3-transition | 3.0.1 | production | ISC |
| d3-zoom | 3.0.0 | production | ISC |
| data-urls | 7.0.0 | développement | MIT |
| debug | 4.4.3 | développement | MIT |
| decimal.js | 10.6.0 | développement | MIT |
| detect-libc | 2.1.2 | développement | Apache-2.0 |
| detectincognitojs | 1.6.2 | production | MIT |
| electron-to-chromium | 1.5.451 | développement | ISC |
| enhanced-resolve | 5.21.6 | développement | MIT |
| entities | 9.0.0 | développement | BSD-2-Clause |
| es-module-lexer | 2.3.2 | développement | MIT |
| esbuild | 0.25.12 | développement | MIT |
| escalade | 3.2.0 | développement | MIT |
| estree-walker | 3.0.3 | développement | MIT |
| eventsource-parser | 3.1.0 | production | MIT |
| expect-type | 1.4.0 | développement | Apache-2.0 |
| fast-blurhash | 1.2.0 | production | ISC |
| fdir | 6.5.0 | développement | MIT |
| filesize | 10.1.6 | production | BSD-3-Clause |
| fsevents | 2.3.2 | développement | MIT |
| fsevents | 2.3.3 | développement | MIT |
| gensync | 1.0.0-beta.2 | développement | MIT |
| graceful-fs | 4.2.11 | développement | ISC |
| highlight.js | 11.12.0 | production | BSD-3-Clause |
| html-encoding-sniffer | 6.0.0 | développement | MIT |
| is-potential-custom-element-name | 1.0.1 | développement | MIT |
| jiti | 2.7.0 | développement | MIT |
| js-tokens | 4.0.0 | production | MIT |
| jsdom | 29.1.1 | développement | MIT |
| jsesc | 3.1.0 | développement | MIT |
| json5 | 2.2.3 | développement | MIT |
| jwt-decode | 4.0.0 | production | MIT |
| katex | 0.18.11 | production | MIT |
| lexical | 0.50.0 | production | MIT |
| libphonenumber-js | 1.13.17 | production | MIT |
| lightningcss | 1.32.0 | développement | MPL-2.0 |
| lightningcss-android-arm64 | 1.32.0 | développement | MPL-2.0 |
| lightningcss-darwin-arm64 | 1.32.0 | développement | MPL-2.0 |
| lightningcss-darwin-x64 | 1.32.0 | développement | MPL-2.0 |
| lightningcss-freebsd-x64 | 1.32.0 | développement | MPL-2.0 |
| lightningcss-linux-arm-gnueabihf | 1.32.0 | développement | MPL-2.0 |
| lightningcss-linux-arm64-gnu | 1.32.0 | développement | MPL-2.0 |
| lightningcss-linux-arm64-musl | 1.32.0 | développement | MPL-2.0 |
| lightningcss-linux-x64-gnu | 1.32.0 | développement | MPL-2.0 |
| lightningcss-linux-x64-musl | 1.32.0 | développement | MPL-2.0 |
| lightningcss-win32-arm64-msvc | 1.32.0 | développement | MPL-2.0 |
| lightningcss-win32-x64-msvc | 1.32.0 | développement | MPL-2.0 |
| linkifyjs | 4.4.0 | production | MIT |
| loose-envify | 1.4.0 | production | MIT |
| lru-cache | 11.5.3 | développement | BlueOak-1.0.0 |
| lru-cache | 5.1.1 | développement | ISC |
| magic-string | 0.30.21 | développement | MIT |
| mdn-data | 2.27.1 | développement | CC0-1.0 |
| mini-svg-data-uri | 1.4.4 | développement | MIT |
| morphdom | 2.7.8 | production | MIT |
| ms | 2.1.3 | développement | MIT |
| nanoid | 3.3.20 | développement | MIT |
| node-releases | 2.0.58 | développement | MIT |
| obug | 2.2.1 | développement | MIT |
| orderedmap | 2.1.1 | production | MIT |
| parse5 | 8.1.1 | développement | MIT |
| pathe | 2.0.3 | développement | MIT |
| picocolors | 1.1.1 | développement | ISC |
| picomatch | 2.3.2 | développement | MIT |
| picomatch | 4.0.5 | développement | MIT |
| playwright | 1.61.1 | développement | Apache-2.0 |
| playwright-core | 1.61.1 | développement | Apache-2.0 |
| postcss | 8.5.25 | développement | MIT |
| postcss-selector-parser | 7.1.7 | développement | MIT |
| prosemirror-changeset | 2.4.4 | production | MIT |
| prosemirror-commands | 1.7.2 | production | MIT |
| prosemirror-dropcursor | 1.8.4 | production | MIT |
| prosemirror-gapcursor | 1.4.1 | production | MIT |
| prosemirror-history | 1.5.1 | production | MIT |
| prosemirror-inputrules | 1.5.1 | production | MIT |
| prosemirror-keymap | 1.2.3 | production | MIT |
| prosemirror-model | 1.25.12 | production | MIT |
| prosemirror-schema-list | 1.5.1 | production | MIT |
| prosemirror-state | 1.4.4 | production | MIT |
| prosemirror-tables | 1.8.5 | production | MIT |
| prosemirror-transform | 1.12.2 | production | MIT |
| prosemirror-view | 1.42.6 | production | MIT |
| punycode | 2.3.1 | développement | MIT |
| react | 18.3.1 | production | MIT |
| react-dom | 18.3.1 | production | MIT |
| react-refresh | 0.18.0 | développement | MIT |
| remarkable | 2.0.1 | production | MIT |
| require-from-string | 2.0.2 | développement | MIT |
| restricted-input | 4.2.0 | production | MIT |
| rollup | 4.62.2 | développement | MIT |
| rope-sequence | 1.3.4 | production | MIT |
| saxes | 6.0.0 | développement | ISC |
| scheduler | 0.23.2 | production | MIT |
| semver | 6.3.1 | développement | ISC |
| siginfo | 2.0.0 | développement | ISC |
| sortablejs | 1.15.7 | production | MIT |
| source-map-js | 1.2.2 | développement | BSD-3-Clause |
| stackback | 0.0.2 | développement | MIT |
| std-env | 4.3.0 | développement | MIT |
| symbol-tree | 3.2.4 | développement | MIT |
| tailwindcss | 4.3.2 | développement | MIT |
| tapable | 2.3.3 | développement | MIT |
| thinking-orbs | 0.3.2 | production | MIT |
| tinybench | 2.9.0 | développement | MIT |
| tinyexec | 1.3.1 | développement | MIT |
| tinyglobby | 0.2.17 | développement | MIT |
| tinyrainbow | 3.2.0 | développement | MIT |
| tippy.js | 6.3.7 | production | MIT |
| tldts | 7.4.16 | développement | MIT |
| tldts-core | 7.4.16 | développement | MIT |
| tough-cookie | 6.0.2 | développement | BSD-3-Clause |
| tr46 | 6.0.0 | développement | MIT |
| tslib | 2.8.1 | développement | 0BSD |
| tslib | 2.8.1 | production | 0BSD |
| undici | 7.30.1 | développement | MIT |
| unique-names-generator | 4.7.1 | production | MIT |
| update-browserslist-db | 1.3.4 | développement | MIT |
| use-sync-external-store | 1.6.0 | production | MIT |
| util-deprecate | 1.0.2 | développement | MIT |
| vite | 6.4.6 | développement | MIT |
| vite-plugin-full-reload | 1.2.0 | développement | MIT |
| vitest | 4.1.12 | développement | MIT |
| w3c-keyname | 2.2.8 | production | MIT |
| w3c-xmlserializer | 5.0.0 | développement | MIT |
| wavesurfer.js | 7.12.10 | production | BSD-3-Clause |
| web-vitals | 5.1.0 | production | Apache-2.0 |
| webidl-conversions | 8.0.1 | développement | BSD-2-Clause |
| whatwg-mimetype | 5.0.0 | développement | MIT |
| whatwg-url | 16.0.1 | développement | MIT |
| why-is-node-running | 2.3.0 | développement | MIT |
| xml-name-validator | 5.0.0 | développement | Apache-2.0 |
| xmlchars | 2.2.0 | développement | MIT |
| yallist | 3.1.1 | développement | ISC |
| zustand | 4.5.7 | production | MIT |
