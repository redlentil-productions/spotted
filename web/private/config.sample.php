<?php
// Copy to config.php (same folder) and fill in. config.php is never committed.
return [
    // Hostinger MySQL: connect to 127.0.0.1 from the site itself.
    'db_dsn'  => 'mysql:host=127.0.0.1;port=3306;dbname=DATABASE_NAME;charset=utf8mb4',
    'db_user' => 'DATABASE_USER',
    'db_pass' => 'DATABASE_PASSWORD',

    // Must match the SPOTTED_SECRET GitHub Actions secret. Generate with:
    //   python3 -c "import secrets; print(secrets.token_hex(32))"
    'secret'  => 'CHANGE_ME',

    'base_url' => 'https://spotted.lentil.red',

    // Use a mailbox that exists on the lentil.red domain so mail isn't flagged as spam.
    'mail_from'     => 'Spotted <spotted@lentil.red>',
    'mail_reply_to' => 'spotted@lentil.red',
    'mail_mode'     => 'mail',   // 'log' writes to private/mail.log instead (testing)

    // Push alerts via ntfy. Topics are "<prefix>-<cam slug>". Use a prefix that's
    // hard to guess so strangers can't post to your topics. '' turns ntfy off.
    'ntfy_server' => 'https://ntfy.sh',
    'ntfy_prefix' => 'spotted-CHANGE_ME',

    // Minimum minutes between notifications for the same cam (on top of the watcher's own).
    'alert_cooldown_min' => 30,

    // How many sighting images to keep on disk for each cam (about 1 GB in all with 80 cams at 40).
    'keep_per_cam' => 40,

    // Used by private/trigger.php (Hostinger cron) to start the watcher workflow.
    // Fine-grained GitHub token: only this repository, Actions: Read and write.
    'github_token' => 'CHANGE_ME',
];
