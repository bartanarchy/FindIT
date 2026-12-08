<?php

// Static information page. It does not need the database.
require_once dirname(__DIR__) . '/app/helpers/ui.php';
require_once dirname(__DIR__) . '/app/helpers/site_info.php';

$info = fiSiteInfo();

fiHead('Privacy | FindIT');
fiPublicNav(null, 'privacy');
?>

<main class="fi-main" id="main">
    <div class="fi-container">
        <div class="fi-narrow">
            <section class="fi-panel fi-prose">
                <p class="fi-panel-kicker">Privacy</p>
                <h1 class="fi-panel-title">Privacy policy</h1>

                <p>
                    FindIT only collects what it needs to run a campus lost-and-found service.
                </p>

                <h2>What we store</h2>
                <ul>
                    <li>Account details: full name, student email, student ID (NIM), and phone number.</li>
                    <li>Your FindIT password, stored only as a one-way hash. We cannot read it.</li>
                    <li>Reports and claims you submit: item details, optional photos, and your answers on claims.</li>
                    <li>Optional profile photo or avatar.</li>
                </ul>
                <p>
                    Names, emails, phone numbers, NIM, item details, and claim answers are
                    encrypted in the database.
                </p>

                <h2>What we never ask for</h2>
                <p>
                    FindIT never asks for the password of your campus email or any other
                    account. If anyone claiming to be FindIT asks for it, do not share it and
                    contact us below.
                </p>

                <h2>How we use it</h2>
                <ul>
                    <li>To verify that you are a campus student and to let you sign in.</li>
                    <li>To match lost items with their owners and let administrators verify claims.</li>
                    <li>To send emails you request: email verification and password reset.</li>
                </ul>
                <p>
                    We do not sell your data, show advertisements, or share it with third
                    parties, except the infrastructure providers needed to host the service
                    (web hosting and database hosting).
                </p>

                <h2>Your choices</h2>
                <p>
                    You can ask us to correct or delete your account and data at any time by
                    contacting us below.
                </p>

                <h2 id="contact">Contact</h2>
            <ul>
                <?php if ($info['email'] !== ''): ?>
                    <li>Email: <a href="mailto:<?= fiE($info['email']) ?>"><?= fiE($info['email']) ?></a></li>
                <?php endif; ?>
                <?php if ($info['social'] !== ''): ?>
                    <li><?= fiE($info['social']) ?></li>
                <?php endif; ?>
                <?php if ($info['email'] === '' && $info['social'] === ''): ?>
                    <li>Email: <a href="mailto:gesangrah@gmail.com">gesangrah@gmail.com</a></li>
                    <li>Phone: <a href="tel:+6281330962428">+62 813 3096 2428</a></li>
                <?php endif; ?>
            </ul>
            </section>
        </div>
    </div>
</main>

<?php fiFooter(); ?>
<?php fiScripts('assets'); ?>
</body>
</html>
