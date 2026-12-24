<?php

namespace StoneScriptPHP;

/**
 * A route handler response that sends a file from disk as a download, instead of a JSON body. The file is written out
 * in chunks, so its size never has to fit in PHP memory, and it is deleted once sent (also when the client gives up).
 *
 * Subclasses ApiResponse for the same reason as {@see RedirectResponse}.
 */
class FileDownloadResponse extends ApiResponse
{
    public function __construct(
        public readonly string $path,
        public readonly string $filename,
        public readonly string $contentType = 'application/octet-stream',
        public readonly bool $deleteAfterSend = true,
    ) {
        parent::__construct('ok', '', null, 200);
        if ($deleteAfterSend) {
            // A client that disconnects mid-download ends the script before the emitter's own cleanup.
            register_shutdown_function(static function () use ($path): void {
                if (is_file($path)) {
                    @unlink($path);
                }
            });
        }
    }
}
