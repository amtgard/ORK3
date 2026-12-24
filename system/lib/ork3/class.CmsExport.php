<?php

/**
 * CmsExport — "Download this site": everything a kingdom, park or the front door
 * has written and uploaded, as one zip its webmasters can keep.
 *
 * The zip is written straight to the browser with files stored uncompressed
 * (photos and PDFs do not shrink), so it needs neither the zip extension, which
 * production does not have, nor room for a second copy on disk.
 */
class CmsExport extends CmsBase
{
    /**
     * What goes in the download.
     *
     * @return array ['data' => site.json contents, 'files' => name in zip => path on disk]
     */
    public function Collect($scopeType, $scopeId)
    {
        global $DB;
        $scopeType = $this->_normalizeScopeType($scopeType);
        $scopeId   = (int)$scopeId;
        $pages     = new CmsPage();
        $nav       = new CmsNav();

        $content = array();
        foreach (array('page', 'post') as $kind) {
            $rows = $this->_rows($kind, $scopeType, $scopeId);
            foreach ($rows as &$row) {
                $row['blocks'] = $pages->GetBlocksForEditor($kind, (int)$row[$kind . '_id']);
            }
            unset($row);
            $content[$kind . 's'] = $rows;
        }

        $files = array();
        $media = $this->_rows('media', $scopeType, $scopeId);
        foreach ($media as &$row) {
            // Names repeat ("IMG_0001.jpg"), so each file is kept under its number.
            $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$row['filename']);
            $row['file'] = 'files/' . (int)$row['media_id'] . '-' . trim($name, '.-');
            $files[$row['file']] = rtrim(DIR_ASSETS, '/') . '/' . $row['path'];
        }
        unset($row);

        return array(
            'data' => array(
                'exported_at' => date('c'),
                'site'        => (new CmsSite())->GetSiteForScope($scopeType, $scopeId),
                'theme'       => (new CmsTheme())->GetActiveTheme($scopeType, $scopeId),
                'menus'       => array(
                    'header' => $nav->ListItems('header', $scopeType, $scopeId),
                    'footer' => $nav->ListItems('footer', $scopeType, $scopeId),
                ),
                'redirects'   => $pages->ListRedirects($scopeType, $scopeId),
                'pages'       => $content['pages'],
                'posts'       => $content['posts'],
                'files'       => $media,
            ),
            'files' => $files,
        );
    }

    /** Every row of one kind in a site, except what is in the Trash. */
    private function _rows($kind, $scopeType, $scopeId)
    {
        global $DB;
        $DB->Clear();
        $DB->scope_type = $scopeType;
        $DB->scope_id   = $scopeId;
        $out = array();
        foreach ($this->_eachRow($DB->DataSet(
            'SELECT * FROM ' . DB_PREFIX . 'cms_' . $kind
            . ' WHERE scope_type = :scope_type AND scope_id = :scope_id AND deleted_at IS NULL'
            . ' ORDER BY ' . $kind . '_id'
        )) as $row) {
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Send a zip to the browser.
     *
     * @param array $texts name in zip => contents
     * @param array $files name in zip => path on disk (missing files are skipped)
     */
    public function SendZip(array $texts, array $files)
    {
        $offset = 0;
        $index  = '';
        $count  = 0;
        $emit = function ($bytes) use (&$offset) {
            $offset += strlen($bytes);
            echo $bytes;
        };
        $entry = function ($name, $crc, $size, $body) use (&$offset, &$index, &$count, $emit) {
            // Bit 11 marks the name as UTF-8; method 0 is "stored".
            $common = pack('vvvvvVVVvv', 20, 0x0800, 0, 0, 0x21, $crc, $size, $size, strlen($name), 0);
            $index .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
            $count++;
            $emit("PK\x03\x04" . $common . $name);
            $body();
        };
        foreach ($texts as $name => $text) {
            $entry($name, crc32($text), strlen($text), function () use ($emit, $text) {
                $emit($text);
            });
        }
        foreach ($files as $name => $path) {
            if (!is_file($path)) {
                continue;
            }
            $size = filesize($path);
            $entry($name, hexdec(hash_file('crc32b', $path)), $size, function () use (&$offset, $path, $size) {
                readfile($path);
                $offset += $size;
            });
            flush();
        }
        $start = $offset;
        $emit($index);
        $emit("PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($index), $start, 0));
    }
}
