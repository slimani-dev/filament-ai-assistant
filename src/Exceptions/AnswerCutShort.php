<?php

namespace Slimani\AiAssistant\Exceptions;

use RuntimeException;

/** The model failed after the first step. Not failoverable: another model would start again and could act twice. */
class AnswerCutShort extends RuntimeException {}
