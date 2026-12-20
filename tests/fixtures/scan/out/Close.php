<?php
namespace Acme\Demo;

class Close
{
    public function block($ch, $img, $fi, $xp)
    {
        foo();
        // trailing comment
        return 1;
    }

    public function braceless($ch, $p)
    {
        if ($ch)
            ;
        if ($ch) ;
        elseif ($p) ;
        else
            ;
        foreach ([1] as $x)
            ;
        while (false) ;
        for ($i = 0; $i < 1; $i++) ;
        do ; while (false);
        if ($ch) ; else ;
        return $ch;
    }

    public function altSyntax($ch, $k)
    {
        if ($ch):
        else:
        endif;
        switch ($k) {
            case 1:
                break;
            case 2: break;
            default:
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
        foo(); bar();
        return 1;
    }

    private function curl_close($ch)
    {
        return $ch;
    }
}
