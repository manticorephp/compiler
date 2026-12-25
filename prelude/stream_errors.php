<?php
// PHP 8.6 stream error API (RFC stream_errors). DEMAND-GATED (Main.php). The stdlib only reports a
// failure through {@see __mc_stream_fail}; everything that names a class lives here.

enum StreamErrorMode
{
    case Error;
    case Exception;
    case Silent;
}

enum StreamErrorStore
{
    case Auto;
    case None;
    case NonTerminating;
    case Terminating;
    case All;
}

enum StreamErrorCode
{
    case None;
    case Generic;
    case ReadFailed;
    case WriteFailed;
    case SeekFailed;
    case SeekNotSupported;
    case FlushFailed;
    case TruncateFailed;
    case ConnectFailed;
    case BindFailed;
    case ListenFailed;
    case AcceptFailed;
    case NotWritable;
    case NotReadable;
    case Disabled;
    case NotFound;
    case PermissionDenied;
    case AlreadyExists;
    case InvalidPath;
    case PathTooLong;
    case OpenFailed;
    case CreateFailed;
    case DupFailed;
    case UnlinkFailed;
    case RenameFailed;
    case MkdirFailed;
    case RmdirFailed;
    case StatFailed;
    case MetaFailed;
    case ChmodFailed;
    case ChownFailed;
    case CopyFailed;
    case TouchFailed;
    case InvalidMode;
    case InvalidMeta;
    case ModeNotSupported;
    case Readonly;
    case RecursionDetected;
    case NotImplemented;
    case NoOpener;
    case PersistentNotSupported;
    case WrapperNotFound;
    case WrapperDisabled;
    case ProtocolUnsupported;
    case WrapperRegistrationFailed;
    case WrapperUnregistrationFailed;
    case WrapperRestorationFailed;
    case FilterNotFound;
    case FilterFailed;
    case CastFailed;
    case CastNotSupported;
    case MakeSeekableFailed;
    case BufferedDataLost;
    case NetworkSendFailed;
    case NetworkRecvFailed;
    case SslNotSupported;
    case ResumptionFailed;
    case SocketPathTooLong;
    case OobNotSupported;
    case ProtocolError;
    case InvalidUrl;
    case InvalidResponse;
    case InvalidHeader;
    case InvalidParam;
    case RedirectLimit;
    case AuthFailed;
    case TimeOut;
    case ArchivingFailed;
    case EncodingFailed;
    case DecodingFailed;
    case InvalidFormat;
    case AllocationFailed;
    case TemporaryFileFailed;
    case LockFailed;
    case LockNotSupported;
    case UserspaceNotImplemented;
    case UserspaceInvalidReturn;
    case UserspaceCallFailed;
}

final readonly class StreamError
{
    public StreamErrorCode $code;
    public string $message;
    public string $wrapperName;
    public int $severity;
    public bool $terminating;

    /** Every failure reported here is fatal to its operation: E_WARNING, terminating. */
    public static function __mc_make(StreamErrorCode $code, string $message, string $wrapperName): StreamError
    {
        $e = new StreamError();
        $e->code = $code;
        $e->message = $message;
        $e->wrapperName = $wrapperName;
        $e->severity = 2;
        $e->terminating = true;
        return $e;
    }
}

class StreamException extends Exception
{
    /** @var StreamError[] */
    private array $errors = [];

    /** @param StreamError[] $errors */
    public static function __mc_make(string $message, int $code, array $errors): StreamException
    {
        $e = new StreamException($message, $code);
        $e->errors = $errors;
        return $e;
    }

    /** @return StreamError[] */
    public function getErrors(): array
    {
        return $this->errors;
    }
}

/**
 * The errors of the last operation that stored any.
 * @param StreamError[]|null $set
 * @return StreamError[]
 */
function __mc_stream_error_store(?array $set = null): array
{
    static $errors = [];
    if ($set !== null) { $errors = $set; }
    return $errors;
}

/** @return StreamError[] */
function stream_last_errors(): array
{
    return __mc_stream_error_store();
}

function stream_clear_errors(): void
{
    __mc_stream_error_store([]);
}

/** A failure on a context that carries `stream` options. $code is php's internal StreamErrorCode number. */
function __mc_stream_error_raise(mixed $options, int $code, string $wrapper, string $message, string $warning): void
{
    $mode = $options['error_mode'] ?? StreamErrorMode::Error;
    $store = $options['error_store'] ?? StreamErrorStore::Auto;
    $handler = $options['error_handler'] ?? null;
    if (!($mode instanceof StreamErrorMode)) {
        throw new TypeError("stream context option 'error_mode' must be of type StreamErrorMode");
    }
    if (!($store instanceof StreamErrorStore)) {
        throw new TypeError("stream context option 'error_store' must be of type StreamErrorStore");
    }
    if ($handler !== null && !is_callable($handler)) {
        __mc_warn($warning);
        throw new TypeError('stream error handler must be a valid callback'
            . (is_string($handler) ? ', function "' . $handler . '" not found or invalid function name' : ''));
    }
    $case = match ($code) {
        24 => StreamErrorCode::UnlinkFailed,
        25 => StreamErrorCode::RenameFailed,
        26 => StreamErrorCode::MkdirFailed,
        27 => StreamErrorCode::RmdirFailed,
        default => StreamErrorCode::OpenFailed,
    };
    $errors = [StreamError::__mc_make($case, $message, $wrapper)];
    if ($store === StreamErrorStore::Terminating || $store === StreamErrorStore::All
        || ($store === StreamErrorStore::Auto && $mode === StreamErrorMode::Silent)) {
        __mc_stream_error_store($errors);
    }
    if ($mode === StreamErrorMode::Exception) {
        throw StreamException::__mc_make($message, $code, $errors);
    }
    if ($mode === StreamErrorMode::Error) {
        __mc_warn($warning);
    }
    if ($handler !== null) {
        $handler($errors);
    }
}

__mc_stream_error_hook(static function (mixed $options, int $code, string $wrapper, string $message, string $warning): void {
    __mc_stream_error_raise($options, $code, $wrapper, $message, $warning);
}, 1);
