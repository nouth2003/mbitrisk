<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

final class VrmPdfReport extends TCPDF
{
    public string $companyName = '';
    public string $logoPath = '';
    public string $generatedAt = '';
    public string $reportTitle = 'Risk Assessment Report';
    public string $generatedLabel = 'Generated';
    public string $pageLabel = 'Page';
    public string $footerNotice = '';
    public string $watermarkText = '';

    public function Header(): void
    {
        $this->SetTextColor(36, 52, 71);
        if ($this->logoPath !== '' && is_file($this->logoPath)) {
            $this->Image($this->logoPath, 12, 8, 30, 0, '', '', 'T', false, 300);
        } else {
            $this->SetFillColor(8, 43, 82);
            $this->RoundedRect(12, 8, 24, 14, 2, '1111', 'F');
            $this->SetTextColor(255, 255, 255);
            $this->SetFont('dejavusans', 'B', 12);
            $this->SetXY(12, 10);
            $this->Cell(24, 8, 'MB', 0, 0, 'C');
        }

        $this->SetXY(48, 8);
        $this->SetFont('dejavusans', 'B', 12);
        $this->Cell(0, 7, $this->companyName, 0, 1, 'R');
        $this->SetX(48);
        $this->SetFont('dejavusans', '', 10);
        $this->Cell(0, 6, $this->reportTitle, 0, 1, 'R');
        $this->SetDrawColor(180, 190, 200);
        $this->Line(12, 24, $this->getPageWidth() - 12, 24);
    }

    public function Footer(): void
    {
        // Footer is rendered after page content, keeping the watermark visible
        // above table backgrounds while retaining low-opacity text.
        if ($this->watermarkText !== '') {
            $this->SetAlpha(0.22);
            $this->SetTextColor(105, 105, 105);
            $this->SetFont('dejavusans', 20);
            $pageWidth = $this->getPageWidth();
            $pageHeight = $this->getPageHeight();
            $watermarkLines = preg_split('/\R/u', $this->watermarkText) ?: [$this->watermarkText];
            $repeatedLines = [];
            foreach ($watermarkLines as $watermarkLine) {
                $repeatedLines[] = implode('   -   ', array_fill(0, 2, $watermarkLine));
            }
            $fullWidthWatermark = implode("\n", $repeatedLines);
            foreach ([0.15, 0.50, 0.85] as $verticalPosition) {
                $centerY = $pageHeight * $verticalPosition;
                $this->StartTransform();
                $this->Rotate(30, $pageWidth / 2, $centerY);
                $this->SetXY(2, $centerY - 10);
                $this->MultiCell($pageWidth - 4, 7, $fullWidthWatermark, 0, 'C', false, 1);
                $this->StopTransform();
            }
            $this->SetAlpha(1);
        }

        $this->SetY(-13);
        $this->SetFont('dejavusans', 'I', 8);
        $this->SetTextColor(100, 100, 100);
        $footer = $this->footerNotice
            . ' | ' . $this->pageLabel . ' '
            . $this->getAliasNumPage() . '/' . $this->getAliasNbPages();
        $this->Cell(0, 8, $footer, 0, 0, 'C');
    }
}
