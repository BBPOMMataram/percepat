<div id="footer">
    <table>
        <tr>
            <td style="width: 50%; vertical-align: top;">
                <div style="width: 180px; text-align: center;">Mengetahui Atasan langsung</div>
                <div style="width: 180px; text-align: center;">Ketua Tim / Penyelia</div>
            </td>
            <td style="width: 50%; vertical-align: top;">
                <div style="width: 180px; margin-left: auto; text-align: center;">Pemohon / Penerima</div>
            </td>
        </tr>
        <tr>
            <td style="width: 50%; vertical-align: bottom;">
                @if ($datapermintaan->status_id >= 2)
                    @if ($kabid)
                        <div style="width: 180px; height: 78px; text-align: center; padding: 6px 0 4px 0;">
                            @if ($kabidSignature)
                                <img src="{{ $kabidSignature }}" alt="ttd kabid" style="height: 70px; width: auto; max-width: 150px;">
                            @endif
                        </div>
                        <div style="width: 180px; text-align: center;">{{ $kabid->name }}</div>
                    @endif
                @endif
            </td>
            <td style="width: 50%; vertical-align: bottom;">
                @if ($datapermintaan->status_id >= 1)
                    @if ($pemohon)
                        <div style="width: 180px; height: 78px; margin-left: auto; text-align: center; padding: 6px 0 4px 0;">
                            @if ($pemohonSignature)
                                <img src="{{ $pemohonSignature }}" alt="ttd pemohon" style="height: 70px; width: auto; max-width: 150px;">
                            @endif
                        </div>
                        <div style="width: 180px; margin-left: auto; text-align: center;">{{ $pemohon->name }}</div>
                    @endif
                @endif
            </td>
        </tr>
        <br />
        <tr>
            <td colspan="2" style="text-align: center; border: 1px solid black;">Penyerahan Barang</td>
        </tr>
        <br />
        <tr>
            <td>Tanggal Penyerahan :
                {{ $datapermintaan->tgl_penyerahan ? $datapermintaan->tgl_penyerahan->isoFormat('D MMM YYYY') : '' }}
            </td>
        </tr>
        <tr>
            <td style="width: 50%; vertical-align: top;">
                <div style="width: 180px; text-align: center;">Mengetahui</div>
                <div style="width: 180px; text-align: center;">Kepala Bagian Tata Usaha</div>
            </td>
            <td style="width: 50%; vertical-align: top;">
                <div style="width: 180px; margin-left: auto; text-align: center;">Yang menyerahkan /<br /> Petugas Gudang</div>
            </td>
        </tr>
        <tr>
            <td style="width: 50%; vertical-align: bottom;">
                @if ($datapermintaan->status_id >= 4)
                    @if ($kasub)
                        <div style="width: 180px; height: 78px; text-align: center; padding: 6px 0 4px 0;">
                            @if ($kasubSignature)
                                <img src="{{ $kasubSignature }}" alt="ttd kasub" style="height: 70px; width: auto; max-width: 150px;">
                            @endif
                        </div>
                        <div style="width: 180px; text-align: center;">{{ $kasub->name }}</div>
                    @endif
                @endif
            </td>
            <td style="width: 50%; vertical-align: bottom;">
                @if ($datapermintaan->status_id >= 3)
                    @if ($penyerah)
                        <div style="width: 180px; height: 78px; margin-left: auto; text-align: center; padding: 6px 0 4px 0;">
                            @if ($penyerahSignature)
                                <img src="{{ $penyerahSignature }}" alt="ttd penyerah" style="height: 70px; width: auto; max-width: 150px;">
                            @endif
                        </div>
                        <div style="width: 180px; margin-left: auto; text-align: center;">{{ $penyerah->name }}</div>
                    @endif
                @endif
            </td>
        </tr>
    </table>
</div>
