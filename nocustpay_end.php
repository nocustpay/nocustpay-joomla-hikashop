<?php

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

$redirectUrl = (string) $this->redirectUrl;

if ($redirectUrl !== '') {
    Factory::getApplication()->getDocument()->getWebAssetManager()->addInlineScript(
        'window.location.href = ' . json_encode($redirectUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';'
    );
}
?>
<div class="hikashop_nocustpay_end" id="hikashop_nocustpay_end">
<?php if ($redirectUrl !== '') : ?>
	<p><?php echo Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_REDIRECTING'); ?></p>
	<a class="btn btn-primary" href="<?php echo htmlspecialchars($redirectUrl, ENT_QUOTES, 'UTF-8'); ?>"><?php echo Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_PAY_NOW'); ?></a>
<?php else : ?>
	<div class="alert alert-danger"><?php echo htmlspecialchars((string) $this->errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
	<a class="btn btn-secondary" href="<?php echo htmlspecialchars(HIKASHOP_LIVE . 'index.php?option=com_hikashop&ctrl=checkout', ENT_QUOTES, 'UTF-8'); ?>"><?php echo Text::_('PLG_HIKASHOPPAYMENT_NOCUSTPAY_CHOOSE_ANOTHER'); ?></a>
<?php endif; ?>
</div>
