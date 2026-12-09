<div style="font-family: Arial, sans-serif; color: #111827; line-height: 1.45;">
    <h2 style="margin: 0 0 10px; color: #0f172a;">Buna{{ $invite->contact_name ? ', ' . $invite->contact_name : '' }}!</h2>

    <p style="margin: 0 0 12px;">
        Va scriu din partea <strong>Modulia</strong>, o platforma care arata in fiecare zi cat castiga o firma
        de constructii pe fiecare santier, pentru firma <strong>{{ $invite->company_name }}</strong>.
    </p>

    <p style="margin: 0 0 12px;">
        Modulia pune fata in fata ce ati vandut, bugetul si costul real, pe fiecare etapa, si va avertizeaza
        din timp unde se depaseste bugetul.
    </p>

    <ul style="margin: 0 0 14px; padding-left: 18px;">
        <li>Vandut, buget, cost real si estimat la final, pe fiecare etapa</li>
        <li>Facturile furnizorilor descarcate automat din SPV (e-Factura)</li>
        <li>Alerta cand o etapa trece peste buget si rezumat in fiecare luni</li>
    </ul>

    <p style="margin: 0 0 16px;">
        Va invitam sa incercati Modulia intr-un pilot fara obligatii - configuram impreuna un proiect demo
        pe masura firmei dumneavoastra.
    </p>

    <p style="margin: 0 0 16px;">
        <a href="{{ $demoUrl }}" style="display: inline-block; background: #F57C00; color: #ffffff; text-decoration: none; padding: 10px 18px; border-radius: 8px; font-weight: bold;">
            Programeaza un demo
        </a>
    </p>

    <p style="margin: 0 0 4px;">Cu stima,</p>
    <p style="margin: 0 0 16px;"><strong>{{ $senderName }}</strong><br />Echipa Modulia</p>

    <p style="margin: 8px 0 0; color: #6b7280;">Modulia - Șantierul devine clar. · modulia.ro</p>
</div>
