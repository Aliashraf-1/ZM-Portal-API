<?php
namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Optional local OCR for an explicitly selected, image-only PDF. No shell
 * commands, remote downloads, file replacement or user-selected executable paths. */
class AiPdfOcr
{
    public function extract(string $bytes): string
    {
        if (!config('services.openai.ocr_enabled',false)) throw new RuntimeException('Scanned PDFs need OCR. Enable the optional local OCR service or supply searchable PDF/text.');
        if (!function_exists('proc_open')) throw new RuntimeException('The host does not permit local OCR processes. Supply searchable PDF/text.');
        if (!str_starts_with($bytes,'%PDF-')||strlen($bytes)>PdfTextExtractor::MAX_FILE_BYTES) throw new RuntimeException('Invalid PDF for OCR.');
        $pdfinfo=$this->binary('ocr_pdfinfo','/usr/bin/pdfinfo');
        $render=$this->binary('ocr_pdftoppm','/usr/bin/pdftoppm');
        $tesseract=$this->binary('ocr_tesseract','/usr/bin/tesseract');
        $languages=(string)config('services.openai.ocr_languages','eng');
        if(!preg_match('/\A[a-z]{3}(?:\+[a-z]{3}){0,3}\z/D',$languages))throw new RuntimeException('The configured OCR language list is invalid.');
        $maxPages=max(1,min(20,(int)config('services.openai.ocr_max_pages',10)));
        $budget=max(10,min(80,(int)config('services.openai.ocr_timeout',45)));
        $end=microtime(true)+$budget;
        $dir=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'zd-ocr-'.bin2hex(random_bytes(16));
        if(!mkdir($dir,0700))throw new RuntimeException('A private OCR workspace could not be created.');
        try{
            $file=$dir.'/source.pdf';
            if(file_put_contents($file,$bytes)!==strlen($bytes))throw new RuntimeException('The OCR input could not be staged.');
            chmod($file,0600);
            $info=$this->run([$pdfinfo,$file],$dir,$end);
            if(!preg_match('/^Pages:\s+(\d+)\s*$/m',$info,$match))throw new RuntimeException('The PDF page count could not be verified for OCR.');
            $pages=(int)$match[1];
            if($pages<1||$pages>$maxPages)throw new RuntimeException('OCR supports at most '.$maxPages.' pages per selected PDF. Split the scanned PDF or provide its OCR text.');
            $this->run([$render,'-f','1','-l',(string)$pages,'-r','150','-scale-to','1800','-png',$file,$dir.'/page'],$dir,$end);
            $files=glob($dir.'/page-*.png')?:[];natsort($files);
            if(count($files)!==$pages)throw new RuntimeException('OCR could not render every page.');
            $text='';
            foreach($files as $image){
                if(!is_file($image)||filesize($image)>12*1024*1024)throw new RuntimeException('A rendered OCR page exceeds the safe size.');
                $text.=$this->run([$tesseract,$image,'stdout','-l',$languages,'--psm','3'],$dir,$end)."\n";
                if(!mb_check_encoding($text,'UTF-8')||mb_strlen($text)>120000)throw new RuntimeException('OCR output is invalid or too large. Split the scanned document.');
            }
            $text=trim($text);
            if(mb_strlen($text)<60)throw new RuntimeException('OCR found insufficient readable text. Provide a searchable PDF or verified transcript.');
            return $text;
        }catch(\Throwable $e){
            if($e instanceof RuntimeException&&str_starts_with($e->getMessage(),'OCR supports at most'))throw $e;
            // Do not expose process stderr, private paths or document contents.
            throw new RuntimeException('Local OCR could not extract this document within its configured limits. Check installed tools and language packs, split the PDF, or supply verified text.');
        }finally{
            foreach(glob($dir.'/*')?:[] as $file)if(is_file($file)||is_link($file))@unlink($file);
            @rmdir($dir);
        }
    }

    private function binary(string $key,string $fallback): string
    {
        $path=(string)config('services.openai.'.$key,$fallback);
        if(!str_starts_with($path,'/')||!is_file($path)||!is_executable($path))throw new RuntimeException('Local OCR tools are not installed or configured. Supply searchable PDF/text.');
        return $path;
    }
    private function run(array $args,string $dir,float $end): string
    {
        $remaining=$end-microtime(true);
        if($remaining<=0)throw new RuntimeException('OCR time budget exhausted.');
        $process=new Process($args,$dir,['OMP_THREAD_LIMIT'=>'1','LC_ALL'=>'C'],null,min(20,$remaining));
        $process->mustRun();
        $output=$process->getOutput();
        if(strlen($output)>524288)throw new RuntimeException('OCR process output exceeded its safe size.');
        return $output;
    }
}
