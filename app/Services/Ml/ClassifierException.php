<?php

namespace App\Services\Ml;

/**
 * The ML service could not be reached, or answered something unexpected. The message is shown to the student
 * in the activity log (in French), and never contains the token.
 */
class ClassifierException extends \RuntimeException {}
