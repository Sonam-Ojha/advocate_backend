<?php

namespace App\Services\Documents\Ocr;

use RuntimeException;

/** The configured OCR engine is switched off or not installed on this server. */
class OcrUnavailableException extends RuntimeException {}
