<?php
namespace YayMatik\Pro\Workflow\Modules;

use YayMatik\Pro\Workflow\Actions\AddBrevoContact;
use YayMatik\Pro\Workflow\Actions\AddMailchimpContact;
use YayMatik\Pro\Workflow\Actions\AddMailchimpTags;
use YayMatik\Pro\Workflow\Actions\SendDiscordMessage;
use YayMatik\Pro\Workflow\Actions\SendGoogleChatMessage;
use YayMatik\Pro\Workflow\Actions\SendHttpRequest;
use YayMatik\Pro\Workflow\Actions\SendSlackMessage;
use YayMatik\Pro\Workflow\Actions\SendTelegramMessage;
use YayMatik\Pro\Workflow\Actions\SendTwilioSms;
use YayMatik\Pro\Workflow\Actions\SendToZapierMake;
use YayMatik\Pro\Workflow\Actions\WaitUntil;
use YayMatik\Pro\Workflow\Conditions\AbSplit;
use YayMatik\Pro\Workflow\Conditions\CriteriaPro;
use YayMatik\Pro\Workflow\Templates\AbandonedCart\CartSeries;
use YayMatik\Pro\Workflow\Templates\AbandonedCart\CartSeriesCoupon;
use YayMatik\Pro\Workflow\Templates\CrossSellUpsell\CrossSellCoupon;
use YayMatik\Pro\Workflow\Templates\CrossSellUpsell\CrossSellFirstTime;
use YayMatik\Pro\Workflow\Templates\CrossSellUpsell\CrossSellRepeat;
use YayMatik\Pro\Workflow\Templates\CrossSellUpsell\UpsellAfter30Days;
use YayMatik\Pro\Workflow\Templates\Login\LoginNoCart;
use YayMatik\Pro\Workflow\Templates\ReviewRequest\ReviewRequestReminder;
use YayMatik\Pro\Workflow\Templates\Welcome\WelcomeSeries;
use YayMatik\Pro\Workflow\Templates\WinBack\WinBackDiscount;
use YayMatik\Pro\Workflow\Templates\WinBack\WinBackFreeShipping;
use YayMatik\Pro\Workflow\Triggers\WebhookReceived;
use YayMatik\Workflow\Conditions\SwitchCases;
use YayMatik\Workflow\Modules\YayMatikModule;

defined( 'ABSPATH' ) || exit;

/** YayMatik steps and data in YayMatik Pro: the free ones plus Pro's. */
class YayMatikProModule extends YayMatikModule {

    public function triggers(): array {
        return array_merge( parent::triggers(), [ WebhookReceived::class ] );
    }

    public function conditions(): array {
        return [ CriteriaPro::class, SwitchCases::class, AbSplit::class ];
    }

    public function actions(): array {
        return array_merge( parent::actions(), [ WaitUntil::class, SendHttpRequest::class, SendToZapierMake::class, SendSlackMessage::class, SendDiscordMessage::class, SendGoogleChatMessage::class, SendTelegramMessage::class, SendTwilioSms::class, AddMailchimpContact::class, AddMailchimpTags::class, AddBrevoContact::class ] );
    }

    public function template_classes(): array {
        return array_merge( parent::template_classes(), [ CartSeries::class, CartSeriesCoupon::class, CrossSellFirstTime::class, CrossSellRepeat::class, CrossSellCoupon::class, UpsellAfter30Days::class, ReviewRequestReminder::class, WelcomeSeries::class, WinBackDiscount::class, WinBackFreeShipping::class, LoginNoCart::class ] );
    }
}
