 ./audit-tools.sh
============================================
  Audit complémentaire - Avatawork
  Projet: .
  Résultats: ./audit-results
============================================

[1/5] gitleaks — Scan de secrets...

    ○
    │╲
    │ ○
    ○ ░
    ░    gitleaks

Finding:     JWT_TOKEN=44984cb9a7d05b689aab4a6e82c6cf82
Secret:      44984cb9a7d05b689aab4a6e82c6cf82
RuleID:      generic-api-key
Entropy:     3.593139
File:        .env
Line:        84
Fingerprint: .env:generic-api-key:84

Finding:     -----BEGIN RSA PRIVATE KEY-----                                 
MIIEowIBAAKCAQEAuzWHNM5f+amCjQztc5QTfJfzCC5J4nuW+L/aOxZ4f8J3Frew
M2c...                                                          
Secret:      -----BEGIN RSA PRIVATE KEY-----                                 
MIIEowIBAAKCAQEAuzWHNM5f+amCjQztc5QTfJfzCC5J4nuW+L/aOxZ4f8J3Frew
M2c...                                                          
RuleID:      private-key
Entropy:     6.024715
File:        vendor/firebase/php-jwt/README.md
Line:        115
Fingerprint: vendor/firebase/php-jwt/README.md:private-key:115

Finding:     ...tripe\StripeClient('sk_test_BQokikJOvBiI2HlWgH4olfQ2');
Secret:      sk_test_BQokikJOvBiI2HlWgH4olfQ2
RuleID:      stripe-access-token
Entropy:     4.226410
File:        vendor/stripe/stripe-php/README.md
Line:        55
Fingerprint: vendor/stripe/stripe-php/README.md:stripe-access-token:55

Finding:     ...b' => ['application/x-msaccess', 'application/mdb', 'application/msacc...
Secret:      application/mdb
RuleID:      generic-api-key
Entropy:     3.506891
File:        vendor/symfony/mime/MimeTypes.php
Line:        2838
Fingerprint: vendor/symfony/mime/MimeTypes.php:generic-api-key:2838

Finding:     ...OPT_SSLKEYPASSWD', 'CURLOPT_SSLKEYTYPE', 'CURLOPT_TLS13_CIPHERS', 'CURLOPT_UNIX_SOCK...
Secret:      CURLOPT_TLS13_CIPHERS
RuleID:      generic-api-key
Entropy:     3.725651
File:        vendor/phpstan/phpstan/phpstan.phar
Line:        125587
Fingerprint: vendor/phpstan/phpstan/phpstan.phar:generic-api-key:125587

Finding:     ...> 'stubs/ext/sodium/sodium_crypto_aead_aes256gcm_keygen.stub', 'sodium_crypto_aead_chacha20poly1305_decrypt' => 'stubs/ext/sodiu...
Secret:      sodium_crypto_aead_chacha20poly1305_decrypt
RuleID:      generic-api-key
Entropy:     4.193252
File:        vendor/phpstan/phpstan/phpstan.phar
Line:        190839
Fingerprint: vendor/phpstan/phpstan/phpstan.phar:generic-api-key:190839

Finding:     ...> 'stubs/ext/sodium/sodium_crypto_aead_chacha20poly1305_ietf_keygen.stub', 'sodium_crypto_aead_chacha20poly1305_keygen' => 'stubs/ext/sodiu...
Secret:      sodium_crypto_aead_chacha20poly1305_keygen
RuleID:      generic-api-key
Entropy:     4.368042
File:        vendor/phpstan/phpstan/phpstan.phar
Line:        190839
Fingerprint: vendor/phpstan/phpstan/phpstan.phar:generic-api-key:190839

Finding:     ...> 'stubs/ext/sodium/sodium_crypto_aead_chacha20poly1305_keygen.stub', 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' => 'stubs/ext/sodiu...
Secret:      sodium_crypto_aead_xchacha20poly1305_ietf_decrypt
RuleID:      generic-api-key
Entropy:     4.305751
File:        vendor/phpstan/phpstan/phpstan.phar
Line:        190839
Fingerprint: vendor/phpstan/phpstan/phpstan.phar:generic-api-key:190839

Finding:     ...> 'stubs/ext/sodium/sodium_crypto_aead_aegis128l_keygen.stub', 'sodium_crypto_aead_aegis256_decrypt' => 'stubs/ext/sodiu...
Secret:      sodium_crypto_aead_aegis256_decrypt
RuleID:      generic-api-key
Entropy:     4.036007
File:        vendor/phpstan/phpstan/phpstan.phar
Line:        190854
Fingerprint: vendor/phpstan/phpstan/phpstan.phar:generic-api-key:190854

3:06AM INF scanned ~136047894 bytes (136.05 MB) in 33.1s
3:06AM WRN leaks found: 9
  ✅ Terminé → ./audit-results/gitleaks-report.json

[2/5] semgrep — Analyse SAST...
Failed to register segfault signal handler! exit_code: 151020033
Failed to register unwind handler for some critical signals, such as SIGSEGV. If we segfault you are on your own and you will receive no backtraces

┌──── ○○○ ────┐
│ Semgrep CLI │
└─────────────┘

⠙ Loading rules from registry...                                                                   
Scanning 2125 files (only git-tracked) with 1144 Code rules:
            
  CODE RULES
                                                                                                   
  Language      Rules   Files          Origin      Rules                                           
 ─────────────────────────────        ───────────────────                                          
  <multilang>      49    2125          Community    1144                                           
  php              40    2119                                                                      
                                                                                                   
                    
  SUPPLY CHAIN RULES
                                                                       
  💎 Sign in with `semgrep login` and run               
     `semgrep ci` to find dependency vulnerabilities and
     advanced cross-file findings.                                     
                                                                       
          
  PROGRESS
   
  ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━ 100% 0:00:05                                                                                                   
                
                
┌──────────────┐
│ Scan Summary │
└──────────────┘
✅ Scan completed successfully.
 • Findings: 27 (27 blocking)
 • Rules run: 89
 • Targets scanned: 2125
 • Parsed lines: ~99.9%
 • No ignore information available
 • For a detailed list of skipped files and lines, run semgrep with the --verbose flag
Ran 89 rules on 2125 files: 27 findings.
💎 Missed out on 3685 pro rules since you aren't logged in!
⚡ Supercharge Semgrep OSS when you create a free account at https://sg.run/rules.

📢 Too many findings? Try Semgrep Pro for more powerful queries and less noise.
   See https://sg.run/false-positives.
  ✅ Terminé → ./audit-results/semgrep-report.json

[3/5] scancode-toolkit — Analyse des licences...
./audit-tools.sh: line 54: scancode-cli: command not found
  ✅ Terminé → ./audit-results/scancode-report.json

[4/5] trivy — Scan CVE...
2026-08-06T03:07:20Z    INFO    [vulndb] Need to update DB
2026-08-06T03:07:20Z    INFO    [vulndb] Downloading vulnerability DB...
2026-08-06T03:07:20Z    INFO    [vulndb] Downloading artifact...        repo="mirror.gcr.io/aquasec/trivy-db:2"
103.60 MiB / 103.60 MiB [------------------------------------------------] 100.00% 3.24 MiB p/s 32s
2026-08-06T03:07:55Z    INFO    [vulndb] Artifact successfully downloaded       repo="mirror.gcr.io/aquasec/trivy-db:2"
2026-08-06T03:07:55Z    INFO    [vuln] Vulnerability scanning is enabled
2026-08-06T03:07:56Z    INFO    Suppressing dependencies for development and testing. To display them, try the '--include-dev-deps' flag.
2026-08-06T03:07:56Z    INFO    Number of language-specific files       num=2
2026-08-06T03:07:56Z    INFO    [composer] Detecting vulnerabilities...
2026-08-06T03:07:56Z    INFO    [npm] Detecting vulnerabilities...
  ✅ Terminé → ./audit-results/trivy-report.json

[5/5] grype — Scan CVE complémentaire...
 ✔ Vulnerability DB                [updated]  
 ✔ Indexed file system                                                                                                   .
 ✔ Cataloged contents                                     cdb4ee2aea69cc6a83331bbe96dc2caa9a299d21329efb0336fc02a82e1839a8
   ├── ✔ Packages                        [361 packages]  
   ├── ✔ Executables                     [9 executables]  
   ├── ✔ File metadata                   [35 locations]  
   └── ✔ File digests                    [35 files]  
 ✔ Scanned for vulnerabilities     [86 vulnerability matches]  
   ├── by severity: 2 critical, 24 high, 60 medium, 0 low, 0 negligible
   └── by status:   86 fixed, 0 not-fixed, 0 ignored 
[0000]  WARN no explicit name and version provided for directory source, deriving artifact ID from the given path (which is 
  ✅ Terminé → ./audit-results/grype-report.json

============================================
  Audit terminé !
  Résultats dans: ./audit-results
============================================
total 1432
drwxr-xr-x   6 macbook  staff     192 Aug  6 03:07 .
drwxrwxr-x@ 53 macbook  staff    1696 Aug  6 03:06 ..
-rw-r--r--   1 macbook  staff    8950 Aug  6 03:06 gitleaks-report.json
-rw-r--r--   1 macbook  staff  377587 Aug  6 03:09 grype-report.json
-rw-r--r--   1 macbook  staff  176257 Aug  6 03:07 semgrep-report.json
-rw-r--r--   1 macbook  staff  158668 Aug  6 03:07 trivy-report.json
MacBook-Pro-de-macbook-2:Avatawork-main-3a25f206 macbook$ at audit-results/grype-report.json | jq -r '.matches[] | select(.vulnerability.severity == "Critical" or .vulnerability.severity == "High") | "\(.vulnerability.severity) | \(.vulnerability.id) | \(.artifact.name) \(.artifact.version) -> Fix: \(.vulnerability.fix.versions[0] // "N/A")"' | sort | uniq
Critical | GO-2026-4337 | stdlib go1.23.12 -> Fix: 1.24.13
High | GHSA-2mrg-gjxq-2gvr | phpoffice/phpspreadsheet 5.8.0 -> Fix: 5.8.1
High | GHSA-6hq5-7373-42rg | phpoffice/phpspreadsheet 5.8.0 -> Fix: 5.8.1
High | GHSA-v5mv-p594-2x33 | guzzlehttp/guzzle 7.14.0 -> Fix: 7.15.2
High | GHSA-xh5m-36r6-47m3 | phpoffice/phpspreadsheet 5.8.0 -> Fix: 5.8.1
High | GO-2025-4007 | stdlib go1.23.12 -> Fix: 1.24.9
High | GO-2025-4009 | stdlib go1.23.12 -> Fix: 1.24.8
High | GO-2025-4013 | stdlib go1.23.12 -> Fix: 1.24.8
High | GO-2025-4155 | stdlib go1.23.12 -> Fix: 1.24.11
High | GO-2026-4601 | stdlib go1.23.12 -> Fix: 1.25.8
High | GO-2026-4870 | stdlib go1.23.12 -> Fix: 1.25.9
High | GO-2026-4946 | stdlib go1.23.12 -> Fix: 1.25.9
High | GO-2026-4947 | stdlib go1.23.12 -> Fix: 1.25.9
High | GO-2026-4971 | stdlib go1.23.12 -> Fix: 1.25.10
High | GO-2026-5037 | stdlib go1.23.12 -> Fix: 1.25.11