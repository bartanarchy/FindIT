<?php

// Static information page. It does not need the database.
require_once dirname(__DIR__) . '/app/helpers/ui.php';
require_once dirname(__DIR__) . '/app/helpers/site_info.php';

$info = fiSiteInfo();

fiHead('About | FindIT');
fiPublicNav(null, 'about');
?>

<main class="fi-main" id="main">
    <div class="fi-container">
        <div class="fi-narrow">
            <section class="fi-panel fi-prose">
                <p class="fi-panel-kicker">About</p>
                <h1 class="fi-panel-title">What is FindIT?</h1>

                <p>
                    FindIT is a lost-and-found information system for students of the
                    Information Technology Department (JTI) at Politeknik Negeri Malang.
                    Students can report items they found, search for belongings they lost,
                    and submit ownership claims that an administrator verifies before
                    anything is handed over.
                </p>

                <h2>Who builds it</h2>
                <p>
                    FindIT is an <strong>independent student project</strong> built for a
                    campus project course. It is <strong>not</strong> an official Polinema
                    website and is not run by the campus IT office.
                </p>
                <ul>
                    <?php if ($info['team'] !== ''): ?>
                        <li>Team: <?= fiE($info['team']) ?></li>
                    <?php endif; ?>
                    <?php if ($info['advisor'] !== ''): ?>
                        <li>Supervising lecturer: <?= fiE($info['advisor']) ?></li>
                    <?php endif; ?>
                    <li>Contact: see the <a href="privacy.php#contact">contact section</a>.</li>
                </ul>

                <h2>How sign-in works</h2>
                <p>
                    You create a FindIT account with your student email
                    (NIM@student.polinema.ac.id) and a password that is used only on FindIT.
                    Please choose a password that is different from your campus email
                    password. FindIT will never ask you for your campus email password, and
                    the team will never ask for it by chat or email.
                </p>

                <h2>Your data</h2>
                <p>
                    Read what we store and why on the <a href="privacy.php">Privacy page</a>.
                </p>
            </section>
        </div>
    </div>
</main>

<?php fiFooter(); ?>
<?php fiScripts('assets'); ?>
</body>
</html>
