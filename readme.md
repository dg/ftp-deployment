FTP Deployment: smart upload
============================

[![Downloads this Month](https://img.shields.io/packagist/dm/dg/ftp-deployment.svg)](https://packagist.org/packages/dg/ftp-deployment)
[![Tests](https://github.com/dg/ftp-deployment/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/dg/ftp-deployment/actions/workflows/tests.yml)
[![Latest Stable Version](https://poser.pugx.org/dg/ftp-deployment/v/stable)](https://github.com/dg/ftp-deployment/releases)
[![License](https://img.shields.io/badge/license-New%20BSD-blue.svg)](https://github.com/dg/ftp-deployment/blob/master/license.md)

FTP deployment is a tool for automated deployment to an FTP server.

There is nothing worse than uploading web applications to FTP server manually,
using tools like Total Commander. (Although, editing files directly on the server
and then trying to keep some kind of synchronization is even worse ;-)

Once the process is automated, it costs you a fraction of time and minimizes the risk of error
(didn't I forget to upload some files?). There are lots of sophisticated deploying techniques available today,
but many people are still using FTP. This tool is designed for them.


Support Me
----------

Do you like FTP Deployment? Are you looking forward to the new features?

[![Buy me a coffee](https://files.nette.org/icons/donation-3.svg)](https://github.com/sponsors/dg)

Thank you!


How it Works
------------

FTP Deployment is a script written in PHP and will automate
the entire process. Just say which local folder to upload and where. This
information is stored in a `deployment.ini` text file, which you can associate
with `deployment` script, so deployment will become a one click thing.

```
php deployment deployment.ini
```

And what does the `deployment.ini` file contain? **Only the `remote` item is required**, all the others are optional:

```ini
; log file (defaults to config file with .log extension)
log = ...

; directory for temporary files (defaults to system's temporary directory)
tempDir = /temp/deployment

; enable colored highlights? (defaults to autodetect)
colors = yes

[my site] ; Optional section (there may be more than one section).
; remote FTP server
remote = ftp://user:secretpassword@ftp.example.com/directory
; you can use ftps://, sftp://, file:// or phpsec:// protocols (sftp requires SSH2 extension; phpsec uses phpseclib library)

; do not like to specify user & password in 'remote'? Use these options:
user = ...
password = ...

; any value may reference an environment variable, which is handy for secrets in CI/CD
password = ${FTP_PASSWORD}

; FTP passive mode
passiveMode = yes

; ftps:// goes through the cURL extension when it is loaded; "no" forces PHP's FTP extension
curl = yes

; verify the certificate of the ftps:// server against man-in-the-middle attacks (needs the cURL extension);
; the certificate has to be issued for the host name in 'remote'
verifyCertificate = yes

; verify the SSH server host key (sftp:// and phpsec://) against man-in-the-middle attacks;
; phpsec:// accepts the full public key, an "SHA256:..." or an MD5 fingerprint, sftp:// only an MD5 or SHA1 hex fingerprint
hostKey = "SHA256:xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"

; local path (optional)
local = .

; run in test-mode? (can be enabled by option -t or --test)
test = no

; files and directories to ignore
ignore = "
	.git*
	project.pp[jx]
	/deployment.*
	/log
	temp/*
	!temp/.htaccess
"

; explicit list of files and directories to include (by default includes all files and directories)
include = "
	/app
	/app/*
	/index.php
"

; is allowed to delete remote files? (defaults to yes)
allowDelete = yes

; jobs to run before uploading
; local jobs are done even if there is no need for synchronization
before[] = local: git diff-index --quiet HEAD  ; ensures Git working directory is clean
before[] = local: composer install --no-dev --classmap-authoritative  ; installs production vendor
before[] = local: lessc assets/combined.less assets/combined.css
before[] = http://example.com/deployment.php?before

; jobs to run after uploading and before uploaded files are renamed
afterUpload[] = http://example.com/deployment.php?afterUpload

; directories to purge after uploading
purge[] = temp/cache

; jobs to run after everything (upload, rename, delete, purge) is done
; local jobs are done even if the synchronization did not take place
after[] = remote: unzip api.zip
after[] = remote: chmod 0777 temp/cache  ; change permissions, relative paths are relative to 'remote', absolute ones to the server root
after[] = upload: config.server.neon app/config.local.neon
after[] = http://example.com/deployment.php?after
after[] = local: git reset HEAD --hard   ; reverts all changes in working directory

; jobs to run at the very end every time: after a successful or failed deployment
; and even if the synchronization did not take place; a failing job does not stop the others
finally[] = remote: unlink setup.php   ; cleans up even if a previous job failed

; files to preprocess (defaults to none)
preprocess = *.js *.css

; compress only files containing the mark /*! (defaults to yes)
requireCompressMark = no

; file which contains hashes of all uploaded files (defaults to .htdeployment)
deploymentFile = .deployment

; "no" is for SFTP servers that refuse chmod; replaced files then lose their permissions (such as 0600 or the executable bit)
; and get the defaults of the server (defaults to yes)
allowChmod = yes

; default permissions for new files (defaults to none)
filePermissions = 0644

; default permissions for new directories (defaults to none)
dirPermissions = 0755
```

In the config file you can create multiple sections (like `[my site]`), so you may have separate
rules for data and for application.

Configuration can also be stored in a [PHP file](deployment.sample.php).

In test mode (with `-t` option) uploading or deleting files is skipped, so you can use it
to verify your settings.

Item `ignore` uses the similar format to [`.gitignore`](http://git-scm.com/docs/gitignore):

```
log - ignore all 'log' files or directories in all subfolders
/log - ignore 'log' file or directory in the root
app/log - ignore 'log' file or directory in the 'app' in the root
data/* - ignore everything inside the 'data' folder, but the folder will be created on FTP
!data/db/file.sdb - make an exception for the previous rule and do not ignore file 'file.sdb'
project.pp[jx] - ignore files or folders 'project.ppj' and 'project.ppx'
```

When you add a path that has already been deployed to `ignore`, the next deployment deletes its files from the server.
To keep them there, deploy as usual first, then add the path to `ignore` and deploy once with `allowDelete = no`.

Files `.git`, `.svn`, `.idea`, `.claude`, `Thumbs.db` and `.DS_Store` are always ignored. Files `*.bak` and `.git*` are
ignored too, unless an exception such as `!.gitlab-ci.yml` says otherwise.

Before the upload starts, after it finishes and after all jobs, you can execute commands or call your scripts on
the server (see `before`, `afterUpload`, `after`), which can, for example, switch the server to a maintenance mode.
Jobs in `finally` run at the end of every deployment, even a failed one, so they can switch the maintenance mode off
or remove temporary files. They are skipped only when the deployment is refused because another one is running.
When the connection to the server fails, the `remote:`, `upload:` and `download:` jobs are skipped, the others run.
If you use PHP config, you can run lambda function with deployment environment:

```php
<?php

return [
	'remote' => 'ftp://user:secretpassword@ftp.example.com/directory',
	'local' => '.',
	'before' => [
		function (Deployment\Server $server, Deployment\Logger $logger, Deployment\Deployer $deployer) {
			... do something
		},
	],
	...
];
```

Syncing a large number of files attempts to run in (something like) a transaction: all files are
uploaded with extension `.deploytmp` and then quickly renamed.

While a deployment runs, a `.htdeployment.running` marker exists on the server. If it is still there
when you start another deployment (because one is already in progress on another machine or a previous
run was interrupted), the tool refuses to start. Pass `--force` to override and deploy anyway.

You can press **Ctrl+C** at any time during deployment. An interactive prompt will appear with three choices:
**[s]kip** the current operation and continue with the next one, **[r]esume** to ignore the interruption,
or **[c]ancel** the entire deployment. Skipped operations are reported at the end. Temporary files are always
cleaned up, and the deployment file on the server is kept consistent even when operations are skipped.
In non-interactive environments (CI/CD), Ctrl+C terminates immediately.

An `.htdeployment` file is uploaded to the server, which contains MD5 hashes of all the files and
is used for synchronization. So the next time you run `deployment`, only modified files are uploaded
and deleted files are deleted from server (if it is not forbidden by the `allowDelete` directive).

Uploaded files can be processed by a preprocessor. These rules are predefined: `.css` files
are compressed using the clean-css and `.js` are minified by UglifyJS or UglifyES (both via Node.js tool).
By default, only files containing the mark `/*!` are compressed; set `requireCompressMark = no` to compress all of them.

There is also a rule for expanding [mod_include](http://httpd.apache.org/docs/current/mod/mod_include.html) Apache directives.
For example, you can create a file `combined.js`:

```
<!--#include file="jquery.js" -->
<!--#include file="jquery.fancybox.js" -->
<!--#include file="main.js" -->
```

This tool will combine scripts together and minify them with the Closure Compiler to speed-up your website.


Installing FTP Deployment
-------------------------

FTP Deployment requires PHP 8.2 or later. It also requires openssl extensions for ftps:// and SSH2 extension for sftp:// connections. With the cURL extension loaded, ftps:// goes through it, which is much faster against servers that insist on reusing the TLS session for data connections (ProFTPD, for one). Some libcurl builds (8.12.x, the one in Ubuntu 24.04) open a new connection for every request, though, and are slower; the tool then suggests `curl = no`, unless `verifyCertificate` is on.

**Security note:** the `ftps://` protocol encrypts the connection but by default does **not** validate the server's TLS certificate, so it is not protected against an active man-in-the-middle attacker. Turn the validation on with `verifyCertificate = yes`; it needs the cURL extension, and the certificate has to be issued for the host name in `remote` (hostings often serve one issued for their own domain, in which case use that name instead of your own). With `sftp://` or `phpsec://` the server is authenticated by the `hostKey` option (see the sample config), which verifies its host key fingerprint.

The easiest way to obtain FTP Deployment is to download [a single PHAR file](https://github.com/dg/ftp-deployment/releases).

If you want to use minification, install [Node.js](https://nodejs.org/en/), [UglifyJS 3](https://www.npmjs.com/package/uglify-js)
for JavaScript minification and [clean-css](https://www.npmjs.com/package/clean-css-cli) for CSS minification.

```
npm install uglify-js -g
npm install clean-css-cli -g
```


Or you can install it using Composer:

```
composer create-project dg/ftp-deployment
```

Are you looking for php_ssh2.dll?
- [php_ssh2.dll for PHP 8.0 x64](https://files.nette.org/misc/8.0-x64/php_ssh2.dll)
- [php_ssh2.dll for PHP 8.1 x64](https://files.nette.org/misc/8.1-x64/php_ssh2.dll)
- [php_ssh2.dll for PHP 8.2 x64](https://files.nette.org/misc/8.2-x64/php_ssh2.dll)

Need SSH authenticate using a public key?

```
publicKey = '/key/id_rsa.pub'
privateKey = '/key/id_rsa'
passPhrase = 'yourpass' #optional - If needed passphrase for privateKey
```


Supported Versions
------------------

Version **3.9** is supported. Versions 3.8 and older have reached their end of support
and receive no further fixes.
