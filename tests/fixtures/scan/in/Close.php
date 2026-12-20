<?php
namespace Acme\Demo;

class Close
{
    public function block($ch, $img, $fi, $xp)
    {
        curl_close($ch);
        @imagedestroy($img);
        \finfo_close($fi);
        foo(); xml_parser_free($xp);
        curl_share_close($this->share);   // trailing comment
        curl_close($this->handles['main']);
        return 1;
    }

    public function braceless($ch, $p)
    {
        if ($ch)
            curl_close($ch);
        if ($ch) curl_close($ch);
        elseif ($p) curl_close($p);
        else
            curl_close($p);
        foreach ([1] as $x)
            curl_close($ch);
        while (false) curl_close($ch);
        for ($i = 0; $i < 1; $i++) curl_close($ch);
        do curl_close($ch); while (false);
        if ($ch) curl_close($ch); else curl_close($p);
        return $ch;
    }

    public function altSyntax($ch, $k)
    {
        if ($ch):
            curl_close($ch);
        else:
            curl_close($k);
        endif;
        switch ($k) {
            case 1:
                curl_close($ch);
                break;
            case 2: curl_close($ch); break;
            default:
                curl_close($ch);
        }
    }

    public function keep($ch, $a)
    {
        $x = $a ? 1 : curl_close($ch);
        $y = $a ?: curl_close($ch);
        $z = curl_close($ch);
        curl_close($ch = curl_init());
        curl_close($this->handle());
        for ($i = 0; curl_close($ch); $i++) {
        }
        $this->curl_close($ch);
        Util::curl_close($ch);
        Other\curl_close($ch);
        done: curl_close($ch);
        $q = \curl_close($ch);
        $s = 'curl_close($ch);';
        // curl_close($ch);
        /* curl_close($ch); */
        $h = <<<TXT
        curl_close($ch);
        TXT;
        return [$x, $y, $z, $s, $h];
    }

    public function sameLine($src, $dst, $ch, $ch2)
    {
        imagedestroy($src); imagedestroy($dst);
        curl_close($ch);curl_close($ch2);
        foo(); curl_close($ch); bar();
        return 1;
    }

    private function curl_close($ch)
    {
        return $ch;
    }
}
