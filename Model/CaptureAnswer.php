<?php
/**
 * Copyright © Amazon.com, Inc. or its affiliates. All Rights Reserved.
 *
 * Licensed under the Apache License, Version 2.0 (the "License").
 * You may not use this file except in compliance with the License.
 * A copy of the License is located at
 *
 *  http://aws.amazon.com/apache2.0
 *
 * or in the "license" file accompanying this file. This file is distributed
 * on an "AS IS" BASIS, WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either
 * express or implied. See the License for the specific language governing
 * permissions and limitations under the License.
 */

namespace Amazon\Pay\Model;

/**
 * Reads the answer of Amazon to a capture of a charge
 *
 * AmazonPayAdapter::captureCharge() returns an error answer as an array with its HTTP status, and does not throw. Only
 * a successful answer carries the charge state. An error answer shows that the capture was not made only when it is a
 * client error that is not retried; after a server error, an empty answer or a retried error the capture may have
 * been made, because the SDK retries 408, 425, 429 and server errors with the same idempotency key. A rejection with
 * InvalidChargeStatus shows that this capture was not made, but not that the charge was not captured by an earlier
 * attempt, see mayFollowEarlierCapture().
 */
class CaptureAnswer
{
    /**
     * HTTP status codes that the Amazon Pay SDK retries
     */
    private const RETRIED_STATUSES = [408, 425, 429];

    /**
     * Charge states that tell what happened to the capture. Any other state, such as Authorized, does not: the
     * charge may show the state from before the capture.
     */
    private const CAPTURE_RESULT_STATES = ['Captured', 'CaptureInitiated', 'Declined', 'Canceled'];

    /**
     * Charge state of a successful answer that tells what happened to the capture, empty otherwise
     *
     * @param mixed $answer
     * @return string
     */
    public function getState($answer)
    {
        if (!is_array($answer) || !in_array($answer['status'] ?? null, [200, 201])) {
            return '';
        }

        $state = (string) ($answer['statusDetails']['state'] ?? '');

        return in_array($state, self::CAPTURE_RESULT_STATES) ? $state : '';
    }

    /**
     * Whether Amazon answered with an error that shows that the capture was not made
     *
     * @param mixed $answer
     * @return bool
     */
    public function isRejected($answer)
    {
        $status = is_array($answer) ? ($answer['status'] ?? null) : null;

        return is_numeric($status) && $status >= 400 && $status < 500
            && !in_array((int) $status, self::RETRIED_STATUSES);
    }

    /**
     * Whether a rejection leaves open that an earlier attempt captured the charge
     *
     * InvalidChargeStatus says that the charge can no longer be captured, for example because an earlier attempt
     * captured it. A charge read right after it as Authorized can still show the state from before that capture, so
     * only a read that shows a capture result (see CAPTURE_RESULT_STATES) decides what happened.
     *
     * @param mixed $answer
     * @return bool
     */
    public function mayFollowEarlierCapture($answer)
    {
        return $this->isRejected($answer) && ($answer['reasonCode'] ?? '') == 'InvalidChargeStatus';
    }

    /**
     * Whether it is not known if the capture was made: no charge state and no rejection
     *
     * @param mixed $answer
     * @return bool
     */
    public function isUncertain($answer)
    {
        return $this->getState($answer) === '' && !$this->isRejected($answer);
    }

    /**
     * Reason code and HTTP status of an error answer, for logs and comments
     *
     * @param mixed $answer
     * @return string
     */
    public function describe($answer)
    {
        if (!is_array($answer)) {
            return 'no answer';
        }

        return trim(($answer['reasonCode'] ?? '') . ' (HTTP status: ' . ($answer['status'] ?? 'none') . ')');
    }
}
