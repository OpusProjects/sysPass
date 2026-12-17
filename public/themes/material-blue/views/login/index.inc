<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2023, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Infrastructure\Adapter\In\Web\View\TemplateInterface;

use function SP\__;

?>

<div id="box-pub-noheader">
    <div class="box-spacer"></div>
    <div id="box-login" class="box-form round">
        <form method="post" name="frmLogin" id="frmLogin" class="form-action"
              data-onsubmit="main/login"
              data-route="login/login">
            <fieldset id="box-data">
                <div class="form-control">
                    <i class="material-icons">perm_identity</i>
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="user" name="user" type="text"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="80" autocomplete="off" autofocus>
                        <label class="mdl-textfield__label"
                               for="user"><?php
                            echo __('User'); ?></label>
                    </div>
                </div>

                <div class="form-control">
                    <i class="material-icons">vpn_key</i>
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="pass" name="pass" type="password"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="255" autocomplete="off">
                        <label class="mdl-textfield__label"
                               for="pass"><?php
                            echo __('Password'); ?></label>
                    </div>
                </div>

                <div id="soldpass" class="extra-hidden form-control">
                    <i class="material-icons">vpn_key</i>
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="oldpass" name="oldpass" type="password"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="255" autocomplete="off">
                        <label class="mdl-textfield__label"
                               for="oldpass"><?php
                            echo __('Previous Password'); ?></label>
                    </div>
                </div>

                <div id="stotpenrol" class="extra-hidden">
                    <p><?php
                        echo __('Scan the code with your authenticator app, or type in the key below it.'); ?></p>
                    <div id="totp-enrol-qr"></div>
                    <p><code id="totp-enrol-secret"></code></p>
                </div>

                <div id="stotp" class="extra-hidden form-control">
                    <i class="material-icons">phonelink_lock</i>
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="totp" name="totp" type="text"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="20" autocomplete="one-time-code">
                        <label class="mdl-textfield__label"
                               for="totp"><?php
                            echo __('Authentication Code'); ?></label>
                    </div>
                </div>

                <div id="smpass" class="extra-hidden form-control">
                    <i class="material-icons">vpn_key</i>
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input id="mpass" name="mpass" type="password"
                               class="mdl-textfield__input mdl-color-text--indigo-400"
                               maxlength="255" autocomplete="off">
                        <label class="mdl-textfield__label"
                               for="mpass"><?php
                            echo __('Master Password'); ?></label>
                    </div>
                </div>

                <?php
                if ($_getvar('from') && $_getvar('from_hash')): ?>
                    <input type="hidden" name="from"
                           value="<?php
                           echo $_e($_getvar('from')); ?>"/>
                    <input type="hidden" name="h"
                           value="<?php
                           echo $_e($_getvar('from_hash')); ?>"/>
                <?php
                endif; ?>

                <input type="hidden" name="login" value="1"/>
                <input type="hidden" name="loggedOut" value="<?php
                echo $_getvar('loggedOut') ? 1 : 0; ?>"/>
                <input type="hidden" name="isAjax" value="1"/>
            </fieldset>
            <div id="box-buttons">
                <button id="btnLogin" type="submit" form="frmLogin"
                        class="mdl-button mdl-js-button mdl-button--fab mdl-js-ripple-effect mdl-button--colored mdl-color--indigo-400"
                        title="<?php
                        echo __('Sign in'); ?>">
                    <i class="material-icons">play_arrow</i>
                </button>
            </div>
        </form>

        <div id="box-recovery" style="display: none">
            <p><?php
                echo __('Each one signs you in once without the app. Keep them safe: they are shown only now.'); ?></p>
            <ul id="login-recovery-codes"></ul>
            <button id="btnRecoveryContinue" type="button"
                    class="mdl-button mdl-js-button mdl-button--raised mdl-button--colored"><?php
                echo __('Continue'); ?></button>
        </div>

        <!-- Close boxData -->
        <?php
        if ($_getvar('mailEnabled')): ?>
            <div id="box-actions">
                <a href="index.php?r=userPassReset"><?php
                    echo __('Forgot password?'); ?></a>
            </div>
        <?php
        endif; ?>
    </div><!-- Close boxLogin -->

    <?php
    if ($_getvar('updated')): ?>
        <div id="box-updated"
             class="round5"><?php
            echo __('Application successfully updated'); ?></div>
    <?php
    endif; ?>

    <?php
    if ($_getvar('isDemo')): ?>
        <div id="demo-info">
            <ul>
                <li title="<?php
                echo __('User'); ?>">
                    <i class="material-icons">perm_identity</i>
                    <span>demo</span>
                </li>
                <li title="<?php
                echo __('Password'); ?>">
                    <i class="material-icons">vpn_key</i>
                    <span>syspass</span>
                </li>
                <li title="<?php
                echo __('Master Password'); ?>">
                    <i class="material-icons">vpn_key</i>
                    <span>12345678900</span>
                </li>
            </ul>
        </div>
    <?php
    endif; ?>
</div>
