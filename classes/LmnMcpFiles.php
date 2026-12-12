<?php
/**
 * LMN MCP connector
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_') && !defined('LMN_MCP_TESTING')) {
    exit;
}

/**
 * Read-only access to source files of modules, themes and overrides, e.g. to compare
 * production with the repository. Only text files under modules/, themes/ and
 * override/ are reachable; configuration files and anything that looks like a key
 * or a credentials file are refused, as are paths leaving those folders (also via links).
 */
class LmnMcpFiles
{
    const ROOTS = ['modules', 'themes', 'override'];
    const TEXT_EXT = ['php', 'tpl', 'twig', 'js', 'mjs', 'ts', 'vue', 'css', 'scss', 'less', 'json', 'xml', 'yml', 'yaml', 'md', 'txt', 'html', 'htm', 'svg', 'csv', 'neon', 'sql', 'po', 'xlf', 'map'];
    const DENY_NAMES = ['/(^|\/)\.env/i', '/(^|\/)(parameters|settings\.inc|config\.inc|credentials|secrets?|auth)\.(php|yml|yaml|json)$/i', '/\.(key|pem|p12|pfx|crt|cer|keystore|jks)$/i', '/(^|\/)\.git(\/|$)/', '/(^|\/)vendor\/.*\/tests?\//i', '/(^|\/)(id_rsa|id_ed25519)/i'];
    const MAX_READ_BYTES = 1048576;
    const MAX_LIST = 5000;

    private $root;
    /** @var LmnMcpMasker */
    private $masker;

    public function __construct($root, LmnMcpMasker $masker)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->masker = $masker;
    }

    /**
     * @return array{0: string, 1: string} absolute real path and normalised relative path
     *
     * @throws LmnMcpToolException
     */
    public function resolve($path, $mustBeFile)
    {
        $rel = trim(str_replace('\\', '/', (string) $path), '/');
        if ($rel === '' || strpos($rel, "\0") !== false || preg_match('#(^|/)\.\.?(/|$)#', $rel)) {
            throw new LmnMcpToolException('Invalid path. Use a path relative to the shop root, e.g. modules/mymodule/mymodule.php.');
        }
        $first = explode('/', $rel, 2)[0];
        if (!in_array($first, self::ROOTS, true)) {
            throw new LmnMcpToolException('Only files under ' . implode('/, ', self::ROOTS) . '/ can be read.');
        }
        foreach (self::DENY_NAMES as $re) {
            if (preg_match($re, $rel)) {
                throw new LmnMcpToolException('This file is not readable through the connector (configuration, keys or credentials).');
            }
        }
        $abs = realpath($this->root . '/' . $rel);
        $base = realpath($this->root . '/' . $first);
        if ($abs === false || $base === false) {
            throw new LmnMcpToolException('Not found: ' . $rel);
        }
        $abs = str_replace('\\', '/', $abs);
        $base = str_replace('\\', '/', $base);
        if ($abs !== $base && strpos($abs, $base . '/') !== 0) {
            throw new LmnMcpToolException('The path leaves the ' . $first . '/ folder.');
        }
        if ($mustBeFile && !is_file($abs)) {
            throw new LmnMcpToolException('Not a file: ' . $rel);
        }
        if (!$mustBeFile && !is_dir($abs)) {
            throw new LmnMcpToolException('Not a folder: ' . $rel);
        }

        return [$abs, $rel];
    }

    public static function isText($rel)
    {
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));

        return in_array($ext, self::TEXT_EXT, true) || basename($rel) === '.htaccess';
    }

    /**
     * Recursive listing with size, mtime and optionally SHA-1 (for comparing with git).
     */
    public function listDir($path, $pattern, $hashes, $maxDepth)
    {
        list($abs, $rel) = $this->resolve($path, false);
        $maxDepth = max(0, min(20, (int) $maxDepth));
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $it->setMaxDepth($maxDepth);
        $files = [];
        $truncated = false;
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            $sub = $rel . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($abs) + 1));
            if (preg_match('#(^|/)(\.git|node_modules)(/|$)#', $sub)) {
                continue;
            }
            if ($f->isDir()) {
                continue;
            }
            if ($pattern !== '' && !fnmatch($pattern, basename($sub)) && !fnmatch($pattern, $sub)) {
                continue;
            }
            if (count($files) >= self::MAX_LIST) {
                $truncated = true;
                break;
            }
            $denied = false;
            foreach (self::DENY_NAMES as $re) {
                if (preg_match($re, $sub)) {
                    $denied = true;
                    break;
                }
            }
            $entry = ['path' => $sub, 'size' => $f->getSize(), 'modified' => date('c', $f->getMTime())];
            if ($denied) {
                $entry['readable'] = false;
            } elseif ($hashes && $f->getSize() <= 20 * self::MAX_READ_BYTES) {
                // Same as "git hash-object <file>", so it can be compared with a repository directly.
                $entry['git_sha1'] = sha1('blob ' . $f->getSize() . "\0" . file_get_contents($f->getPathname()));
            }
            $files[] = $entry;
        }
        usort($files, function ($a, $b) {
            return strcmp($a['path'], $b['path']);
        });

        return ['folder' => $rel, 'files' => $files, 'count' => count($files), 'truncated' => $truncated];
    }

    public function read($path, $fromLine, $lines)
    {
        list($abs, $rel) = $this->resolve($path, true);
        if (!self::isText($rel)) {
            throw new LmnMcpToolException('Only text files can be read (' . implode(', ', self::TEXT_EXT) . ').');
        }
        $size = filesize($abs);
        if ($size > self::MAX_READ_BYTES * 20) {
            throw new LmnMcpToolException('The file is larger than 20 MB.');
        }
        $content = (string) file_get_contents($abs);
        $all = preg_split('/\r\n|\n|\r/', $content);
        $total = count($all);
        $fromLine = max(1, (int) $fromLine);
        $lines = max(1, min(5000, (int) $lines));
        $slice = array_slice($all, $fromLine - 1, $lines);
        $text = implode("\n", $slice);
        if (strlen($text) > self::MAX_READ_BYTES) {
            $text = substr($text, 0, self::MAX_READ_BYTES) . "\n…[cut at 1 MB]";
        }
        if (!preg_match('//u', $text)) {
            $text = function_exists('mb_convert_encoding') ? mb_convert_encoding($text, 'UTF-8', 'UTF-8') : $text;
        }

        return [
            'path' => $rel,
            'size' => $size,
            'modified' => date('c', filemtime($abs)),
            'git_sha1' => sha1('blob ' . strlen($content) . "\0" . $content),
            'total_lines' => $total,
            'from_line' => $fromLine,
            'to_line' => min($total, $fromLine + count($slice) - 1),
            'content' => $this->masker->maskText($text),
        ];
    }
}
