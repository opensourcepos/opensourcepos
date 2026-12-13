<?php

use Config\OSPOS;

?>

    </main>

    <footer class="flex-shrink-0 text-body-secondary small fw-semibold bg-secondary-subtle py-3 d-print-none">
        <div class="container-lg d-flex flex-wrap justify-content-center align-items-center">
            <div>
                <span>© 2010 - <?= date('Y') ?></span>
            </div>
            <div>
                <span class="d-none d-xl-block"> · <a href="https://opensourcepos.org" class="text-body-secondary" target="_blank" rel="noopener">opensourcepos.org</a> · </span>
                <span class="d-xl-none"> · opensourcepos.org · </span>
            </div>
            <div>
                <span><?= esc(config('App')->application_version) ?> -</span>
                <span class="d-none d-xl-inline"><a href="https://github.com/opensourcepos/opensourcepos/commit/<?= esc(config(OSPOS::class)->commit_sha1) ?>" class="text-body-secondary" target="_blank" rel="noopener"><?= esc(substr(config(OSPOS::class)->commit_sha1, 0, 6)); ?></a></span>
                <span class="d-xl-none"><?= esc(substr(config(OSPOS::class)->commit_sha1, 0, 6)); ?></span>
            </div>
        </div>
    </footer>

    <script type="text/javascript" src="js/bs-tooltips.js"></script>
    <script type="text/javascript" src="js/bs-modal_switch_content.js"></script>
</body>

</html>
