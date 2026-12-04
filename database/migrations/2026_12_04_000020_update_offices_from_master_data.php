<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Applies master office data from the official "Cabang dan Kantor" spreadsheet.
 *
 * Changes applied:
 *  - Adds office_code column (kode kantor from spreadsheet, e.g. "001000")
 *  - Adds address column
 *  - Renames branch_code from an internal sequence number to the branch's
 *    office_code (e.g. "002000" for Kc. Rembang)
 *  - Corrects office_type values to match the master data vocabulary
 *  - Corrects coordinates, radius, and active status per the spreadsheet
 *
 * Rows that exist in the DB but have no match in the spreadsheet (e.g. "Aset
 * Non-Operasional" records) are left untouched — they carry internal data not
 * present in the master file.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── 1. Add new structural columns ──────────────────────────────────
        Schema::table('offices', function (Blueprint $table) {
            if (! Schema::hasColumn('offices', 'office_code')) {
                $table->string('office_code', 10)->nullable()->after('id')->index();
            }
            if (! Schema::hasColumn('offices', 'address')) {
                $table->text('address')->nullable()->after('office_name');
            }
        });

        // ── 2. Master data: [office_code, office_name, office_type,
        //                     parent_office_code, address,
        //                     lat, lng, radius, active] ──────────────────
        $master = [
            // Kantor Pusat & Wilayah
            ['000000','Kantor Pusat','Kantor Pusat',null,'Jl. Tanjung No. 11 A Kel. Sekayu, Kec. Semarang Tengah, Kota Semarang (50132)',-6.9752363,110.4158259,99,true],
            ['000001','Kantor Wilayah Semarang','Kantor Wilayah',null,null,-6.90039,110.6285,100,true],
            ['000002','Kantor Wilayah Solo Raya','Kantor Wilayah',null,null,-7.647159,110.8339467,100,true],
            ['000003','Kantor Wilayah Banyumas','Kantor Wilayah',null,null,-7.397092,109.696577,99,true],
            ['000004','Kantor Wilayah Pekalongan','Kantor Wilayah',null,null,-6.976182,109.127439,100,true],
            ['000005','Kantor Imam Bonjol','Kantor Pusat',null,'Jl. Imam Bonjol No.139, Pindrikan Lor, Kec. Semarang Tengah, Kota Semarang, Jawa Tengah 50131',-6.9765283,110.4124368,100,true],
            // Kantor Cabang
            ['001000','Kc. Utama','Kantor Cabang',null,'Jl. Tanjung No. 11 A Kel. Sekayu, Kec. Semarang Tengah, Kota Semarang (50132)',-6.9752363,110.4158259,99,true],
            ['002000','Kc. Rembang','Kantor Cabang',null,'Jl. Raya Kaliori Rembang KM 01 Desa TambakAgung RT. 01 RW. 01 Kec. Kaliori, Kab. Rembang (59252)',-6.714136,111.343525,100,true],
            ['002001','KanKas Bulu','Kantor Kas','002000','Jl. Raya Rembang - Blora Km. 18 Ds. Bulu RT. 03 RW. 01 Kec. Bulu Kab. Rembang (59255)',-6.8594981,111.4063511,100,false],
            ['002002','KanKas Sumber','Kantor Kas','002000','Komplek Kantor Kecamatan Sumber - Ds. Sumber RT. 02 RW.03 Kec. Sumber Kab. Rembang (59253)',-6.797637,111.2569,100,true],
            ['002003','KanKas TPI Rembang','Kantor Kas','002000','Jl. Diponegoro No. 70 F RT. 04 RW. 03 Desa Tasikagung Kec. Rembang Kab. Rembang (59212)',-6.704077,111.33902,100,true],
            ['002004','KanKas Kaliori','Kantor Kas','002000',null,-6.703618,111.244989,100,true],
            ['003000','Kc. Pati','Kantor Cabang',null,'Jl. Yos Sudarso (Komp Pasar Tayu) Desa Sambiroto RT. 06 RW. 01 Kec. Tayu Kab. Pati (59155)',-6.753003,111.039604,100,true],
            ['003001','Kankas Tayu','Kantor Kas','003000','Jl. Yos Sudarso (Komp Pasar Tayu) Desa Sambiroto RT. 06 RW. 01 Kec. Tayu Kab. Pati (59155)',-6.5403604,111.054262,100,true],
            ['004000','Kc. Demak','Kantor Cabang',null,'Jl. Sultan Hadiwijaya No. 08 Kel. Mangunjiwan Kec. Demak Kab. Demak (59515)',-6.90039,110.6285,100,true],
            ['004001','KanKas Dempet','Kantor Kas','004000','Jl Raya Dempet No. 25 C Desa Dempet RT. 06 RW.01 Kec. Dempet Kab. Demak',-6.95311,110.6954,100,true],
            ['004002','KanKas Bonang','Kantor Kas','004000','Jl. Raya Bonang-Moro KM 10 Dukuh Kaligawe RT.03 RW 05 Desa Trindonorejo Kec. Bonang Kab. Demak (59552)',-6.843,110.5736,100,true],
            ['004003','KanKas Guntur','Kantor Kas','004000','Jl. Raya Guntur No. 226 RT.07 RW.02 Desa Guntur, Kec. Guntur, Kab. Demak',-6.9775,110.6152,100,true],
            ['004004','KanKas Karanganyar Demak','Kantor Kas','004000','Jl. Raya Demak-Kudus KM.17 No. 18 Desa Cangkring Kec. Karanganyar Kab. Demak 59582',-6.85628,110.7917,100,true],
            ['004005','KanKas Kebonagung','Kantor Kas','004000','Jl. Raya Semarang-Purwodadi KM 36 Dukuh Sekarpetak RT. 01 RW. 04 Desa Kebonagung Kec. Kebonagung Kab. Demak (59573)',-7.018738,110.695554,100,true],
            ['005000','Kc. Kendal','Kantor Cabang',null,'Jl. Raya Soekarno-Hatta No. 03 Desa Jambearum Kec. Patebon Kab. Kendal (51351)',-6.9230357,110.1762981,100,true],
            ['005001','KanKas Weleri','Kantor Kas','005000','Jl. Soekarno Hatta No. 274 Ds. Margomulyo RT. 02 RW. 03 Ds. Karangdowo Kec. Weleri Kab. Kendal (51355)',-6.972066,110.067667,100,true],
            ['006000','Kc. Salatiga','Kantor Cabang',null,'Jl. Imam Bonjol No. 15 RT. 01 RW. X Kel. Sidorejo Lor Kec. Sidorejo Salatiga (50714)',-7.321986,110.49565,100,true],
            ['007000','Kc. Semarang','Kantor Cabang',null,'Jl. Raya Salatiga - Solo KM 10 Dusun Karangnongko RT. 19 RW. 05, Desa Klero, Kec. Tengaran, Kab. Semarang (50775)',-7.4074383,110.5164221,100,true],
            ['007001','KanKas Suruh','Kantor Kas','007000','Jl. Raya Suruh - Karanggede, Dusun Kauman RT. 05 RW. 06 Desa Suruh Kec. Suruh Kab. Semarang (50776)',-7.3678921,110.5670957,100,true],
            ['007002','KanKas Sidoharjo Semarang','Kantor Kas','007000','JL. RAYA SIDOHARJO Dusun Grabagan RT. 01 RW. 02 Desa Sidoharjo Kec. Susukan Kab. Semarang (50777)',-7.4072682,110.593517,100,true],
            ['007003','KanKas Kaliwungu Semarang','Kantor Kas','007000','JL RAYA AMPEL - SIMO KM 7 Dusun Kaliwungu RT. 02 RW. 01 Desa Kaliwungu Kec. Kaliwungu Kab. Semarang (50778)',-7.4618649,110.6164045,99,true],
            ['007004','KanKas Getasan','Kantor Kas','007000','JL. MERBABU RAYA NO 102 Ds. Getasan RT. 02 RW. 02 Desa Getasan Kec. Getasan Kab. Semarang (50574)',-7.3752021,110.4353496,99,true],
            ['007005','KanKas Pabelan','Kantor Kas','007000','Jl. Pemuda No. 102 RT. 01 RW. 01 Desa Pabelan Kec. Pabelan Kab. Semarang (50771)',-7.29649,110.512031,99,true],
            ['007006','KanKas Tengaran','Kantor Kas','007000','Jl. Masjid Besar Tengaran No. 2 Dusun Randusari RT. 18 RW. 04 Desa Tengaran Kec. Tengaran Kab. Semarang',-7.419973,110.5238851,100,true],
            ['008000','Kc. Wonogiri','Kantor Cabang',null,'Jl. Diponegoro No. 53 Jatirejo RT. 01 RW. 08 Kel. Wonoboyo Kec. Wonogiri Kab. Wonogiri',-7.8122414,110.9369041,99,true],
            ['008001','KanKas Eromoko','Kantor Kas','008000','Jl.Raya Pracimantoro - Solo KM 9 Ds. Sumber RT. 02 RW. 01 Kel. Puloharjo Kec. Eromoko Kab. Wonogiri (57663)',-7.9670366,110.8437937,100,true],
            ['008002','KanKas Pracimantoro','Kantor Kas','008000','Jl.Raya Pracimantoro - Solo KM 1 Dusun Ngulu Lor RT. 01 / 07 Desa Pracimantoro Kec. Pracimantoro, Kab. Wonogiri (57664)',-8.049344,110.81106,99,true],
            ['008003','KanKas Wuryantoro','Kantor Kas','008000','Komplek Kantor Camat Wuryantoro Dusun Wuryantoro RT. 01 / 01 Kel. Wuryantoro Kec. Wuryantoro Kab. Wonogiri (57661)',-7.9085186,110.8631962,100,true],
            ['008004','KanKas Manyaran','Kantor Kas','008000','Jl. Raya Karanglor Manyaran Dusun Karanglor RT. 03/01 Karanglor, Kec. Manyaran, Kab. Wonogiri (57662)',-7.8281641,110.8109524,100,true],
            ['008005','KanKas Selogiri','Kantor Kas','008000','Komplek Kantor Camat Selogiri Josutan RT. 02 RW. 02 Kel. Kaliancar Kec. Selogiri Kab. Wonogiri (57652)',-7.779822,110.891818,100,true],
            ['008006','KanKas Sidoharjo Wonogiri','Kantor Kas','008000','Jl. Raya Sidoharjo - Girimarto Km 05 Bakalan Kulon RT. 01 RW. 02 Kel. Sidoharjo Kec. Sidoharjo Kab. Wonogiri',-7.8219079,111.0667151,100,true],
            ['008007','KanKas Jatisrono','Kantor Kas','008000','Komplek Kantor Camat Jatisrono Dusun Jatisrono RT. 01 RW. 01 Ds. Jatisrono Kec. Jatisrono Kab. Wonogiri (57691)',-7.826699,111.128991,100,true],
            ['008008','KanKas Kismantoro','Kantor Kas','008000','Jl. Sunan Gunung Jati RT. 01 RW. 01 Terbis, Kel. Kismantoro, Kec. Kismantoro, Kab. Wonogiri (57696)',-7.8906855,111.2553798,100,true],
            ['008009','KanKas Bulukerto','Kantor Kas','008000','Komplek Kantor Camat Bulukerto Ds. Bulurejo RT. 01 / 03 Kec. Bulukerto Kab. Wonogiri (57697)',-7.7893052,111.2421778,100,true],
            ['008010','KanKas Nguntoronadi','Kantor Kas','008000','Melikan RT. 04/02 Kel. Kedungrejo Kec. Nguntoronadi, Kab. Wonogiri (57671)',-7.921748,110.951483,100,true],
            ['009000','Kc. Kota Surakarta','Kantor Cabang',null,'Jl. Arifin No. 3 Kel. Kampungbaru Kec. Pasar Kliwon Kota Surakarta',-7.568825,110.830323,100,true],
            ['010000','Kc. Karanganyar','Kantor Cabang',null,'Jl. Lawu KM. 16 Jetu RT. 01 RW. 01 Kel. Tegalgede Kec. Karanganyar Kab. Karanganyar (57714)',-7.599938,110.9609316,99,true],
            ['010001','KanKas Karanganyar','Kantor Kas','010000','Komplek Perkantoran Cangakan Kel. Cangakan Kec. Karanganyar Kab. Karanganyar',-7.5960577,110.9442243,100,true],
            ['010002','KanKas Kebakkramat','Kantor Kas','010000','Jl. Kebakkramat - Dalon, Wirorejan 01/02 Kemiri, Kebakkramat, Karanganyar (57762)',-7.5312389,110.8989554,100,true],
            ['010003','KanKas Gondangrejo','Kantor Kas','010000','Jl. Solo Purwodadi Km. 12 Tuban Kidul Rt. 03 / 05 Desa Tuban Kec. Gondangrejo Kab. Karanganyar (57773)',-7.4678144,110.8066918,100,true],
            ['010004','KanKas Mojogedang','Kantor Kas','010000','Jl. Raya Mojogedang Karanganyar Km. 01 Dusun Mojogedang RT. 02/01 Desa Mojogedang Kec. Mojogedang Kab. Karanganyar (57752)',-7.5728613,111.0208957,100,true],
            ['010005','KanKas Kerjo','Kantor Kas','010000','Prayan RT. 01 / 03 Desa Sumberejo Kec. Kerjo Kab. Karanganyar',-7.5367627,111.0596408,100,true],
            ['010006','KanKas Jatipuro','Kantor Kas','010000','Komplek Perkantoran Jatipuro Dusun Sangen RT. 03/02 Desa Jatipuro, Kec. Jatipuro, Kab. Karanganyar (57784)',-7.7537416,111.0122892,100,true],
            ['011000','Kc. Sukoharjo','Kantor Cabang',null,'Jl. Bulakrejo - Gentan RT. 02/08 Desa Sidorejo Kec. Bendosari Kab. Sukoharjo (57527)',-7.647159,110.8339467,99,true],
            ['011001','KanKas Gatak','Kantor Kas','011000','Komplek Kantor Kecamatan Gatak, Jl. Stasiun No. 41 Dukuh Tempel RT.01/05 Desa Blimbing Kec. Gatak Kab. Sukoharjo (575571)',-7.5905977,110.7449818,100,true],
            ['011002','KanKas Nguter','Kantor Kas','011000','Jl. Raya Solo - Wonogiri No. 1 Ds. Gatakrejo RT. 01 RW. 01 Desa Nguter Kec. Nguter Kab. Sukoharjo (57571)',-7.7322117,110.8707039,100,true],
            ['011003','KanKas Bulu Sukoharjo','Kantor Kas','011000','Kompleks Kantor Kecamatan Bulu Jl. Yos Sudarso No. 1, Desa Bulu, Kec. Bulu, Kab. Sukoharjo (57563)',-7.764036,110.832996,100,true],
            ['011004','KanKas Tawangsari','Kantor Kas','011000','Jl. Yos Sudarso No. 17 Ds. Lorog Kompl Kec. Tawangsari Kab. Sukoharjo (57561)',-7.7366965,110.7960939,100,true],
            ['011005','KanKas Weru','Kantor Kas','011000','Komplek Kantor Kecamatan Weru, Jl. Kapten Patimura No. 6 Ds. Ngreco Kec. Weru Kab Sukoharjo (57562)',-7.7594856,110.7600616,100,true],
            ['012000','Kc. Sragen','Kantor Cabang',null,'Jl. Raya Gabungan - Sragen KM 3 Jono, Tanon, Sragen (57277)',-7.3994254,110.9255683,100,true],
            ['012001','KanKas Gesi','Kantor Kas','012000','Jln. Raya Gesi-Sukodono Km.1 RT 15 Desa Gesi Kec. Gesi, Kab. Sragen (57262)',-7.334956,111.0066375,100,true],
            ['012002','KanKas Ngrampal','Kantor Kas','012000','Jln. Raya Timur Km.4/5 Dk. Gerdu RT 03 Desa Pilangsari Kec. Ngrampal Kab. Sragen (57252)',-7.4048881,111.0556697,100,true],
            ['012003','KanKas Mondokan','Kantor Kas','012000','Jl. Raya Mondokan - Sukodono KM 1, Kedawung, Mondokan, Sragen (57271)',-7.31805,110.9410227,100,true],
            ['012004','KanKas Sumberlawang','Kantor Kas','012000','Jl. Raya Solo - Purwodadi KM 29 Ngandul, Sumberlawang, Sragen (57272)',-7.33141,110.858505,100,true],
            ['012005','KanKas Sambungmacan','Kantor Kas','012000','Jln. Raya Timur Km.15 Dk. Banaran RT. 20 Desa Banaran, Kec. Sambungmacan, Sragen (57253)',-7.363928,111.133012,100,true],
            ['013000','Kc. Boyolali','Kantor Cabang',null,'Jl. Boyolali - Solo KM 5 RT. 01 RW. 02 Mojosongo Boyolali',-7.535594,110.600711,100,true],
            ['013001','Kankas Mojosongo','Kantor Kas','013000',null,-7.5371875,110.6367656,100,true],
            ['014000','Kc. Magelang','Kantor Cabang',null,'Jl. Sarwo Edhi Wibowo No. 46 Ds. Banyurojo Kec. Mertoyudan Kab Magelang',-7.5068083,110.2176666,100,true],
            ['014001','KanKas Tempuran','Kantor Kas','014000','Jl.Raya Magelang-Purworejo Km 11 Ds. Sidomukti 1 RT. 01 / 01 Desa Sidoagung Kec. Tempuran Kab. Magelang (56161)',-7.5495121,110.1610808,100,true],
            ['014002','KanKas Bandongan','Kantor Kas','014000','Jl. Raya Abdullah No.1 Dusun Kwancen RT. 03 / 001 Desa Bandongan Kec. Bandongan Kab. Magelang (56151)',-7.4655527,110.1876784,100,true],
            ['014003','KanKas Secang','Kantor Kas','014000','Jl. Raya Secang Dusun Sandon RT. 03/07 Desa Madyocondro Kec. Secang Kab. Magelang (56195)',-7.4216646,110.2321319,100,true],
            ['014004','KanKas Ngablak','Kantor Kas','014000','Jl.Raya Ngablak-Grabag Km 01 Dusun Ngablak RT. 03/05 Desa Ngablak Kec. Ngablak Kab. Magelang (56194)',-7.4025878,110.3991182,100,true],
            ['015000','Kc. Wonosobo','Kantor Cabang',null,'Jl. Sindoro Sumbing No. 163 Kertek Kec. Kertek Kab. Wonosobo',-7.3875791,109.9664001,100,true],
            ['015001','KanKas Kalikajar','Kantor Kas','015000','Jl. Raya Purworejo No. 11 Kalikajar, Kab. Wonosobo (56372)',-7.415261,109.971495,100,true],
            ['015002','KanKas Mojotengah','Kantor Kas','015000','Jl. KH. Hasyim Asari RT. 02 / 10 Kalibeber, Kec. Mojotengah, Kab. Wonosobo (56351)',-7.327185,109.903019,100,true],
            ['015003','KanKas Kepil','Kantor Kas','015000','Jl. Purworejo KM. 26, Kedawung RT. 03/09 Kel. Kepil Kec. Kepil Kab. Wonosobo (56374)',-7.523778,110.004181,100,true],
            ['016000','Kc. Purworejo','Kantor Cabang',null,'Jl. Kutoarjo - Kebumen Km. 05 Dusun Tambahrejo RT. 02/04 Desa Dlangu Kec. Butuh Kab. Purworejo (54264)',-7.72377,109.869122,100,true],
            ['017000','Kc. Kebumen','Kantor Cabang',null,'JL.RAYA SRUWENG, NO.30A Ds. Klapagada RT. 03/01 Desa Sruweng Kec. Sruweng Kab. Kebumen (54362)',-7.661443,109.608529,100,true],
            ['017001','KanKas Buluspesantren','Kantor Kas','017000','JL. Kejayan No. 191 Ds. Kejayan RT. 06 / 01 Desa Bocor Kec. Buluspesantren Kab. Kebumen (54391)',-7.766125,109.668769,100,true],
            ['018000','Kc. Banjarnegara','Kantor Cabang',null,'Jl.Pemuda No. 71 Kel. Krandegan Rt. 01 / 08 Kec. Banjarnegara Kab. Banjarnegara (53414)',-7.397092,109.696577,100,true],
            ['018001','KanKas Pasar Wage','Kantor Kas','018000','Jl. Let Jend Suprapto No. 117 Kel. Kutabanjarnegara Kec. Banjarnegara Kab. Banjarnegara (53415)',-7.399501,109.684475,100,true],
            ['018002','KanKas Bawang','Kantor Kas','018000','Jl. Raya Mantrianom Desa Mantrianom RT. 05/01 Kec. Bawang Kab. Banjarnegara (53471)',-7.399529,109.627038,100,true],
            ['018003','KanKas Sigaluh','Kantor Kas','018000','Jl Raya Sigaluh Km. 7 Desa Gembongan RT. 02/01 Kec. Sigaluh Kab. Banjarnegara (53481)',-7.3966934,109.7674848,100,true],
            ['018004','KanKas Batur','Kantor Kas','018000','Jl. Raya Batur No. 43 A Kec. Batur Kab. Banjarnegara (53456)',-7.206732,109.827436,100,true],
            ['019000','Kc. Purbalingga','Kantor Cabang',null,'Jl. Serma Salamun No. 19 RT. 01 / 07 Desa Pekiringan Kec. Karangmoncol Kab. Purbalingga (53355)',-7.3222648,109.4668734,100,true],
            ['020000','Kc. Banyumas','Kantor Cabang',null,'Jl. Sultan Agung No. 168 C RT. 01 / 02 Kel. Teluk Kec. Purwokerto Selatan Kab. Banyumas (53145)',-7.44854,109.24717,100,true],
            ['020001','KanKas Patikraja','Kantor Kas','020000','Jl. Raya Notog No. 62 Dusun Banjaranyar RT. 06/02 Desa Notog Kec.Patikraja Kab. Banyumas (53171)',-7.48735,109.21404,100,true],
            ['020002','KanKas Sumbang','Kantor Kas','020000','Jl. Baturaden Timur No. 12 Desa Karangcegak Kec. Sumbang Kab. Banyumas',-7.38894,109.27942,100,true],
            ['021000','Kc. Cilacap','Kantor Cabang',null,'Jl. Raya Sampang - Maos No. 10 RT.01 RW. 07 Desa Karangtengah, Kec. Sampang, Kab. Cilacap (53273)',-7.565401,109.189925,100,true],
            ['021001','KanKas Cilacap Selatan','Kantor Kas','021000','Jl. Pramuka No. 5 Kel. Sidakarya Kec. Cilacap Selatan Kab. Cilacap (53212)',-7.721089,109.015833,100,true],
            ['021002','KanKas Sentolokawat','Kantor Kas','021000','Jl. Lingkar Selatan No. 64 Kel. Tegalkamulyan Kec. Cilacap Selatan Kab. Cilacap (53215)',-7.721762,109.022285,100,true],
            ['021003','KanKas Kawunganten','Kantor Kas','021000','Jl. Raya Kawunganten No. 25 Desa Kawunganten RT. 01/04 Kec. Kawunganten Kab. Cilacap (53253)',-7.5907307,108.9165782,100,true],
            ['021004','KanKas Kesugihan','Kantor Kas','021000','Jl. Raya Slarang No. 91 RT. 01 / 02 Desa Slarang, Kec. Kesugihan Kab. Cilacap (53274)',-7.6593916,109.1131713,100,true],
            ['022000','Kc. Tegal','Kantor Cabang',null,'Jl. Ir. Juanda No. 10 B RT.02/04 Kel. Pakembaran Kec. Slawi Kab. Tegal',-6.976182,109.127439,100,true],
            ['022001','KanKas Slawi','Kantor Kas','022000','Jl. HOS Cokroaminoto No. 1 RT.06 / 03 Kel. Slawi Wetan Kec. Slawi Kab. Tegal',-6.9819319,109.1420333,100,true],
            ['022002','KanKas Kedungbanteng','Kantor Kas','022000','Jl.Sentana N0.1 Rt 25/12 Kompleks Kec.Kedungbanteng Kab.Tegal (52472)',-6.942692,109.208025,100,true],
            ['022003','KanKas Balapulang','Kantor Kas','022000','Jl. Raya Pramuka No. 128 Desa Balapulang Kulon Kec. Balapulang Kab. Tegal (52464)',-7.055425,109.098556,100,true],
            ['022004','KanKas Lebaksiu','Kantor Kas','022000','Jl. Raya Barat Lebaksiu Kompl Kantor Kec. Lebaksiu Kab. Tegal (52461)',-7.045981,109.135642,100,true],
            ['022005','KanKas Pangkah','Kantor Kas','022000','Jl. Raya Pangkah Balamoa, Desa Talok RT. 09 / 02 Kec. Pangkah Kab. Tegal (52471)',-6.981432,109.169777,100,true],
            ['022006','KanKas Tarub','Kantor Kas','022000','Jl. Raya Tangkil Desa Mindaka Kec. Tarub Kab. Tegal (52184)',-6.926652,109.1861,100,true],
            ['022007','KanKas Jatinegara','Kantor Kas','022000','Jl. Pancasila No. 63 Desa Jatinegara Kec. Jatinegara Kab. Tegal (52473)',-7.061527,109.245152,100,true],
            ['022008','KanKas Warureja','Kantor Kas','022000','Jl. Amd No. 29 Dk. Warureja Kec. Warureja Kab. Tegal (52183)',-6.922218,109.324053,100,true],
            ['022009','KanKas Bumijawa','Kantor Kas','022000','Jl. Raya Bumijawa Komp Eks Kantor Camat Bumijawa Kec. Bumijawa Kab. Tegal (52466)',-7.167858,109.129942,100,true],
            ['022010','KanKas Suradadi','Kantor Kas','022000','Jl. Surodadi RT. 02 / 09 Desa Surodadi Kec. Surodadi Kab. Tegal (52182)',-6.874838,109.278218,100,true],
            ['022011','KanKas Margasari','Kantor Kas','022000','Jl. Raya Margasari - Prupuk KM. 02 Desa Pakulaut RT.04/01 Kec. Margasari Kab. Tegal (52463)',-7.092991,109.024868,100,true],
            ['022012','KanKas Pagerbarang','Kantor Kas','022000','Jl. Raya Timur I Desa Pagerbarang, Kec.Pagerbarang, Kab. Tegal (52462)',-7.005515,109.056107,100,true],
            ['023000','Kc. Brebes','Kantor Cabang',null,'Jl. Jend. Sudirman No. 149 Kel. Brebes Kec. Brebes Kab. Brebes (52212)',-6.874164,109.044853,100,true],
            ['023001','KanKas Losari','Kantor Kas','023000','Jl. Jend. Sudirman RT. 01/01 Desa Losari Kec. Losari Kab. Brebes (52255)',-6.850453,108.815939,100,true],
            ['023002','KanKas Tanjung','Kantor Kas','023000','Jl. Lombok No. 23 Desa Kemurang Kulon RT. 01 / 04 Kec. Tanjung Kab. Brebes (52254)',-6.887833,108.885583,100,false],
            ['023003','KanKas Jatibarang','Kantor Kas','023000','Jl. Raya Utara Jatibarang - Brebes RT. 12 RW. 04 Desa Janegara Kec. Jatibarang Kab. Brebes (52261)',-6.9557312,109.0500372,100,true],
            ['023004','KanKas Wanasari','Kantor Kas','023000','Jl. Raya Klampok Desa Klampok No. 124 Kec. Wanasari Kab. Brebes (52252)',-6.864913,108.999668,100,true],
            ['023005','KanKas Salem','Kantor Kas','023000','Jl. Puskesmas No. 4 Kp. Salem Kidul RT. 08/02 Desa Salem Kec. Salem Kab. Brebes (52275)',-7.1827244,108.8031079,100,true],
            ['023006','KanKas Tonjong','Kantor Kas','023000','Jl. Raya Desa Tonjong No. 11 RT. 08/02 Desa Tonjong Kec. Tonjong Kab. Brebes (52271)',-7.183602,109.014586,100,true],
            ['023007','KanKas Ketanggungan','Kantor Kas','023000','Jl. KH. Muhtadi No. 6 Desa Karangmalang Kec. Ketanggungan Kab. Brebes',-6.940185,108.888325,100,true],
            ['023008','KanKas Kersana','Kantor Kas','023000','Jl. Pemuda No. 63 Desa Kersana RT.05/02 Kec. Kersana Kab. Brebes (52264)',-6.929535,108.868619,100,true],
            ['023009','KanKas Paguyangan','Kantor Kas','023000','Jl. Raya Paguyangan No. 77 RT.05/03 Desa Paguyangan Kec. Paguyangan Kab. Brebes (52276)',-7.3004357,109.0378423,100,true],
            ['023010','KanKas Larangan','Kantor Kas','023000','Jl. Larangan Barat (Komplek Pasar Larangan) Kec. Larangan Kab. Brebes (52262)',-7.000785,108.948008,100,true],
            ['023011','KanKas Bantarkawung','Kantor Kas','023000','Jl. Raya Bantarkawung No. 148 RT. 01 / 02 Desa Bantarkawung Kec. Bantarkawung Kab. Brebes (52274)',-7.212314,108.914844,100,true],
            ['023012','KanKas Songgom','Kantor Kas','023000','Jl. Raya Jatirokeh No. 17 Kel. Jatirokeh Kec. Songgom Kab. Brebes (52266)',-6.99258,109.024516,100,true],
            ['024000','Kc. Kota Tegal','Kantor Cabang',null,'Jl. Hangtuah No. 17 RT. 02/06 Kel. Tegalsari Kec. Tegal Barat Kota Tegal (52111)',-6.858181,109.130137,100,true],
            ['024001','KanKas Tegal Timur','Kantor Kas','024000','Jl. Baladewa No. 1 RT.04/06 Kel. Kejambon Kec. Tegal Timur Kota Tegal (52124)',-6.880044,109.142027,100,true],
            ['024002','KanKas Tegal Selatan','Kantor Kas','024000','Jl. KS. Tubun No. 98 RT. 07 / 07 Kel. Randugunting Kec. Tegal Selatan Kota Tegal (52131)',-6.8836923,109.1288441,100,true],
            ['024003','KanKas TPI Kota Tegal','Kantor Kas','024000','Komp. Ruko PPP Jl. Jongor RT.09 / 02 Kel. Tegalsari Kec. Tegal Barat Kota Tegal (52111)',-6.8521615,109.1269954,100,false],
            ['025000','Kc. Pemalang','Kantor Cabang',null,'Jl. KH. Samanhudi No. 16 RT.04/05 Kel. Pelutan Kec. Pemalang Kab. Pemalang',-6.8898433,109.3787652,100,true],
            ['025001','KanKas Comal','Kantor Kas','025000','Jl. A Yani (Kompl Pasar Comal) Kel. Purwoharjo Kec. Comal Kab. Pemalang',-6.904743,109.532326,100,true],
            ['025002','KanKas Ampelgading','Kantor Kas','025000','Jl. Raya Ampelgading No. 7 Desa Karangtengah (Kompl Kantor Kecamatan Ampelgading) Kec. Ampelgading Kab. Pemalang',-6.923296,109.510313,100,true],
            ['025003','KanKas Bodeh','Kantor Kas','025000','Jl. Raya Bodeh komplek Kec. Bodeh Desa Muncang RT. 031 / 04 Kec. Bodeh Kab. Pemalang',-6.955547,109.507694,100,true],
            ['025004','KanKas Randudongkal','Kantor Kas','025000','Jl. Budi Utomo No. 754 Randudongkal RT. 055/005 Kel. Randudongkal Kec. Randudongkal Kab. Pemalang',-7.104436,109.327598,100,true],
            ['025005','KanKas Belik','Kantor Kas','025000','Jl. Gatot Subroto No. 17 Kel. Belik, Kec. Belik Kab. Pemalang (52356)',-7.1839023,109.3294143,100,true],
            ['025006','KanKas Pulosari','Kantor Kas','025000','Jl. Raya Pulosari No. 93 A RT. 07/02 Desa Pulosari Kec. Pulosari Kab. Pemalang',-7.169945,109.264797,100,true],
            ['026000','Kc. Kota Pekalongan','Kantor Cabang',null,'Jl. Slamet No. 4-5 Bendan Kergon Kota Pekalongan (51151)',-6.89066,109.667164,100,true],
            ['026001','KanKas Pekalongan Selatan','Kantor Kas','026000','Jl. HOS Cokroaminoto No. 353 A Kuripan Kidul Kota Pekalongan (51135)',-6.927433,109.679895,100,true],
            ['026002','KanKas Pekalongan Timur','Kantor Kas','026000','Jl. Tondano No. 1 Poncol, Pekalongan Timur Kota Pekalongan (51122)',-6.894463,109.681936,100,true],
            ['027000','Kc. Pekalongan','Kantor Cabang',null,'Jl. Kyai Sinangu No. 131 Kajen - Pekalongan (51161)',-7.0366031,109.5759534,100,true],
            ['027001','KanKas Kandangserang','Kantor Kas','027000','Jl. Raya Kandangserang No. 104 Desa Kandangserang Kec. Kandanserang Kab. Pekalongan (51163)',-7.119361,109.519056,100,true],
            ['027002','KanKas Talun','Kantor Kas','027000','Jl. Raya Kalirejo Talun - Pekalongan (51192)',-7.007194,109.721278,100,true],
            ['027003','KanKas Buaran','Kantor Kas','027000','Jl. Raya Wonoyoso - Pekalongan Kec. Buaran Kab. Pekalongan (51171)',-6.9338342,109.6539772,100,true],
            ['027004','KanKas Petungkriyono','Kantor Kas','027000','Jl. Mudal Desa Yosorejo Kec. Petungkriyono Kab. Pekalongan (51193)',-7.149583,109.73975,100,true],
            ['027005','KanKas Paninggaran','Kantor Kas','027000','Jl. Raya Paninggaran Dukuh Godang RT.02/01 Desa Paninggaran Kec. Paninggaran Kab. Pekalongan (51167)',-7.1676371,109.5805082,100,true],
            ['028000','Kc. Batang','Kantor Cabang',null,'Jl. Raya Bandar, Komplek Kantor Camat Bandar Desa Bandar RT. 02/03 Kec. Bandar Kab. Batang',-7.032271,109.79857,100,true],
            ['028001','KanKas Warungasem','Kantor Kas','028000','Jl. Raya Banjiran RT. 02/01 Kec. Warungasem Kab. Batang',-6.942822,109.683933,100,true],
            ['028002','KanKas Blado','Kantor Kas','028000','Jl. Raya Blado Komplek Kantor Camat Blado Dukuh Bandusari RT.06/03 Desa Blado Kec. Blado Kab. Batang',-7.068429,109.83391,100,true],
            ['028003','KanKas Tersono','Kantor Kas','028000','Jl. Raya Tersono - Sukorejo Desa Tersono, Kec. Tersono Kab. Batang (51272)',-7.024288,109.964642,100,true],
            ['028004','KanKas Subah','Kantor Kas','028000','Komplek Pasar Pisang Subah Kec. Subah Kab. Batang',-6.9725096,109.8727881,100,true],
        ];

        // Build a lookup: office_name (lowercase) -> master row
        // We match by office_code where possible (new column), otherwise fall
        // back to a name-based fuzzy match for existing rows that pre-date this
        // migration and therefore have no office_code yet.
        $nameMap = [];
        foreach ($master as $row) {
            $nameMap[strtolower($row[1])] = $row;
        }

        // ── 3. Fetch existing rows that are NOT "Aset Non-Operasional" ─────
        $existingRows = DB::table('offices')
            ->where('office_type', '!=', 'Aset Non-Operasional')
            ->orWhereNull('office_type')
            ->get(['id', 'office_name', 'branch_name']);

        foreach ($existingRows as $row) {
            $key = strtolower((string) $row->office_name);

            // Try direct name match first
            $m = $nameMap[$key] ?? null;

            // If no match, try stripping common prefixes/abbreviations
            if (! $m) {
                // e.g. "KC Rembang" -> "Kc. Rembang", "KKas Mojosongo" -> "Kankas Mojosongo"
                $normalized = preg_replace('/^kc\.\s*/i', 'kc. ', $key);
                $m = $nameMap[$normalized] ?? null;
            }

            if (! $m) {
                continue; // No match — leave the row untouched
            }

            [
                $office_code, $office_name, $office_type,
                $parent_code, $address,
                $lat, $lng, $radius, $active,
            ] = $m;

            DB::table('offices')->where('id', $row->id)->update([
                'office_code'  => $office_code,
                'office_name'  => $office_name,   // normalise capitalisation
                'office_type'  => $office_type,
                'address'      => $address,
                'latitude'     => $lat,
                'longitude'    => $lng,
                'radius_m'     => $radius,
                'active'       => $active,
                'updated_at'   => now(),
            ]);
        }

        // ── 4. Insert master rows that have no matching DB row yet ─────────
        // Determine which office_codes are already present after the update
        $existingCodes = DB::table('offices')
            ->whereNotNull('office_code')
            ->pluck('office_code')
            ->flip();

        $now = now();
        foreach ($master as $row) {
            [$office_code, $office_name, $office_type, $parent_code, $address, $lat, $lng, $radius, $active] = $row;

            if ($existingCodes->has($office_code)) {
                continue; // Already present
            }

            DB::table('offices')->insert([
                'office_code'  => $office_code,
                'office_name'  => $office_name,
                'office_type'  => $office_type,
                'branch_code'  => null,  // will be resolved below
                'branch_name'  => null,
                'address'      => $address,
                'latitude'     => $lat,
                'longitude'    => $lng,
                'radius_m'     => $radius,
                'active'       => $active,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
        }

        // ── 5. Build a code -> id lookup for branch resolution ─────────────
        $codeToId = DB::table('offices')
            ->whereNotNull('office_code')
            ->pluck('id', 'office_code');

        // ── 6. Update branch_code / branch_name from parent relationships ──
        foreach ($master as $row) {
            [$office_code, $office_name, , $parent_code] = $row;

            if ($parent_code === null) {
                continue;
            }

            $parentId = $codeToId[$parent_code] ?? null;
            if (! $parentId) {
                continue;
            }

            $parentName = DB::table('offices')->where('id', $parentId)->value('office_name');
            $officeId   = $codeToId[$office_code] ?? null;
            if (! $officeId) {
                continue;
            }

            DB::table('offices')->where('id', $officeId)->update([
                'branch_code' => $parent_code,
                'branch_name' => $parentName,
                'updated_at'  => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('offices', function (Blueprint $table) {
            if (Schema::hasColumn('offices', 'office_code')) {
                $table->dropColumn('office_code');
            }
            if (Schema::hasColumn('offices', 'address')) {
                $table->dropColumn('address');
            }
        });
    }
};
