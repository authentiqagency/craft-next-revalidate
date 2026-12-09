<?php

namespace authentiqagency\nextrevalidate\controllers;

use authentiqagency\nextrevalidate\Plugin;
use authentiqagency\nextrevalidate\services\Revalidator;
use craft\web\Controller;
use yii\web\Response;

class DefaultController extends Controller
{
    /**
     * "Refresh all pages now" button of the utility.
     */
    public function actionSend(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('utility:next-revalidate');

        if (Plugin::getInstance()->revalidator->sendEverything(Revalidator::SOURCE_MANUAL)) {
            $this->setSuccessFlash('All pages refreshed.');
        } else {
            $this->setFailFlash('The frontend could not be reached. See the log below.');
        }

        return $this->redirectToPostedUrl();
    }
}
